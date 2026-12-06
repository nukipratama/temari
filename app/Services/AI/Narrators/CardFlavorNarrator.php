<?php

declare(strict_types=1);

namespace App\Services\AI\Narrators;

use App\Enums\Badge;
use App\Models\AI\Analysis;
use App\Models\RunCard;
use App\Services\AI\Agent\AgentToolbox;
use App\Services\AI\Agent\Tools\CardIdentityTool;
use App\Services\AI\Agent\Tools\EffortContextTool;
use App\Services\AI\Agent\Tools\KmSplitsTool;
use App\Services\AI\Agent\Tools\PersonalRecordsTool;
use App\Services\AI\Agent\Tools\PlanContextTool;
use App\Services\AI\Agent\Tools\RunSummaryTool;
use App\Services\AI\Agent\Tools\WeatherTool;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\AnalysisType;
use App\Services\AI\ChatCallOptions;
use App\Services\AI\StructuredChatCaller;
use App\Services\Run\Metrics\RelativeEffort;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\Plan\TrainingBaseline;
use Illuminate\Support\Carbon;

class CardFlavorNarrator
{
    private const string SYSTEM_PROMPT = <<<'PROMPT'
        Task: give 1 flavor sentence, max 30 words, for an activity card. Every card
        has a rarity (Common, Uncommon, Rare, Epic, Legendary) + a special move +
        badges. When mentioning rarity in the sentence, use those exact English
        labels.

        DATA: the card itself is in the context: rarity (use rarity_label if you
        mention it), special move, and its badges. The run behind it isn't handed
        to you up front. Fetch it yourself through the available tools -- call what
        you need, and if what comes back suggests another call would give a
        materially better answer, make it before writing the flavor line. Don't
        front-load every tool into one turn out of habit; read results as you go.
        NEVER make up a number you never fetched. If the run behind this card has
        no detailed data, no tools are offered: write from the card alone.

        Weave the badge combination, pacing, and weather into 1 sentence that shows
        why this card is special. Name the special move if it's distinctive, name a
        specific badge if there is one, mention the weather if it was extreme
        ("33-degree heat" or "rain").

        BUT: badge names and special move names are labels, not a story. Don't just
        string them together with connectors. State what earned that label, the
        number or the moment behind it, so the name actually means something.
        Wrong: "got the Z2 Master badge, carried by the Calm & Steady special move."
        That's two names glued together, no substance.
        Right: "you held Z2 for 90% of the run, seriously patient, no wonder the
        move is 'Calm & Steady'."

        WIND: only mention wind if it was strong or gusty (weather_wind_speed_kmh or
        weather_wind_gust_kmh is high) AND it actually played a role, e.g. a
        headwind that made a negative split more impressive. Wind isn't a mandatory
        detail on every card, skip it if it was calm.

        RAIN: check weather_rain_source. "observed" is fine to state plainly ("ran
        through rain"). "forecast" is just a prediction, so hedge ("might've caught
        some drizzle"), don't claim "heavy rain".

        PACING: negative_split true = the second half was faster, fine to praise.
        decoupling.relation "flat" or "down" = good aerobic efficiency, "up" past a
        big decoupling.pct is the opposite -- there is no sign to read yourself,
        that call is already made. But if these two fields aren't present (no
        stream data), NEVER make any claim about pacing or negative splits at all,
        focus on the badge, weather, or special move instead.

        WHAT IT BEAT: get_personal_records lists the records this run actually broke.
        A card backed by a real PR is the best flavor line available, so use it when
        the list has something in it: name the distance and let the record do the
        work. If the list is empty, or the tool isn't offered on this card at all,
        NEVER mention a PR or a personal record. An empty list means this run broke
        nothing, not that the data is missing.

        WHAT WAS ASKED: get_planned_sessions returns what the training plan put
        on the board for the day behind this card. The best use of it is the
        gap: a long run cut short, a tempo held at the pace it asked for, or
        ran_anyway true, meaning they ran a day they had already excused
        themselves from. That last one is a card in itself. An empty list means
        no plan covered that day, so say nothing about a plan. When this_run_km
        is present, this card is one of runs_that_day: completed_km and the
        day's verdict are the whole day's, so this card's distance is
        this_run_km, and the gap is the day's, never this run's alone.

        ANTI-PATTERN:
        - A generic sentence that could apply to any card.
        - Repeating the same formula for the same rarity.
        - Congratulating instead of describing. "Great run, well deserved card" says
          nothing about this card.
        - Exclamation points, and emoji. The card already has a rarity, an aura, and
          artwork; the sentence is the only quiet part of the screen.

        Good examples:
        - "'Silent Steps' went Rare because the second half was quicker than the
          first, in rain, which is not the usual order of events."
        - "Common card, but 'New Morning' on a day you'd already excused yourself from
          is the kind of session nobody talks you into."
        - "your fastest 5k landed inside this one, and the Legendary label is just the
          receipt."
        PROMPT;

    public function __construct(
        private readonly StructuredChatCaller $caller,
        private readonly RelativeEffort $relativeEffort,
        private readonly TrainingBaseline $trainingBaseline,
        private readonly VdotEstimator $vdotEstimator,
        private readonly TrainingPaceCalculator $paceCalculator,
    ) {
    }

    public function generate(RunCard $card): string
    {
        $card->loadMissing('activity.detail');

        $decoded = $this->caller->call(
            kind: 'card_flavor',
            systemPrompt: self::SYSTEM_PROMPT."\n\n".NarratorContinuity::RULE,
            context: [
                ...new CardIdentityTool($card)->handle([]),
                ...NarratorContinuity::fields($this->previousFlavors($card)),
            ],
            schemaName: 'TemariCardFlavor',
            requiredKeys: ['flavor'],
            options: new ChatCallOptions(
                temperature: 0.8,
                userId: $card->activity->user_id,
                maxTokens: 400,
                toolbox: $this->toolbox($card),
            ),
        );

        assert(is_string($decoded['flavor']));

        return HeadlineCase::oneLiner($decoded['flavor'], [
            $card->special_move,
            ...Badge::promptLabelsFor((array) ($card->badges ?? [])),
        ]);
    }

    /**
     * The athlete's most recently narrated flavor lines on other cards, newest first.
     *
     * @return list<string>
     */
    private function previousFlavors(RunCard $card): array
    {
        $contents = Analysis::query()
            ->where('subject_type', RunCard::class)
            ->where('analysis_type', AnalysisType::CardFlavor)
            ->where('status', AnalysisStatus::Done)
            ->where('subject_id', '!=', $card->id)
            ->whereIn('subject_id', RunCard::query()->forUser($card->activity->user_id)->select('id'))
            ->orderByDesc('generated_at')
            ->orderByDesc('id')
            ->limit(NarratorContinuity::WINDOW)
            ->pluck('content')
            ->all();

        return array_values(array_filter($contents, is_string(...)));
    }

    /**
     * The run behind the card, while that run still has its detail row — a
     * card whose activity was never detailed gets no reads at all, rather than
     * tools that answer null to everything.
     */
    public function toolbox(RunCard $card): AgentToolbox
    {
        $activity = $card->activity;
        $detail = $activity->detail;

        if ($detail === null) {
            return new AgentToolbox([]);
        }

        $asOf = $detail->start_date_local ?? Carbon::now();

        return new AgentToolbox([
            new RunSummaryTool($activity, $detail),
            new KmSplitsTool($activity, $detail),
            new WeatherTool($activity, $detail),
            new EffortContextTool($activity, $detail, $this->relativeEffort),
            new PersonalRecordsTool($activity, $detail),
            new PlanContextTool($activity->user, $asOf, $asOf, $this->trainingBaseline, $this->vdotEstimator, $this->paceCalculator, $activity->id),
        ]);
    }
}
