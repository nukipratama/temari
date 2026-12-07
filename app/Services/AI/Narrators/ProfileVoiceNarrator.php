<?php

declare(strict_types=1);

namespace App\Services\AI\Narrators;

use App\Models\User;
use App\Services\AI\Agent\AgentToolbox;
use App\Services\AI\Agent\Tools\LifetimeStatsTool;
use App\Services\AI\Agent\Tools\PersonaMixTool;
use App\Services\AI\Agent\Tools\PlanAdherenceTool;
use App\Services\AI\Agent\Tools\ProgressionSignalTool;
use App\Services\AI\Agent\Tools\TrainingPacesTool;
use App\Services\AI\ChatCallOptions;
use App\Services\AI\StructuredChatCaller;
use App\Services\AI\TemariPersona;
use App\Services\Run\LifetimeStats;
use App\Services\Run\Metrics\TrainingPaceCalculator;
use App\Services\Run\Metrics\VdotEstimator;
use App\Services\Run\ProgressionSeriesBuilder;
use Illuminate\Support\Carbon;

/**
 * The Profile page's single Temari voice ("What Temari says about you"): one LLM call
 * that reads who the runner is from their mood mix and backs that reading with
 * their own history.
 */
class ProfileVoiceNarrator
{
    private const string SYSTEM_PROMPT_TEMPLATE = <<<'PROMPT'
        Task: ONE paragraph (3-4 sentences, max 110 words) for the profile page,
        using "I" as the subject. Output THREE fields, in this order:
        evidence_primary, evidence_secondary, profile_voice.

        Threadwork mood vocabulary: %s.

        This is one whole reading of who the user is as a runner, not two things
        stitched together. The rule: the mood spread is the CLAIM, the history
        numbers are the EVIDENCE. So every number you mention needs to show up as a
        reason the claim is true, not as a standalone fact.

        DATA: the numbers aren't handed to you up front. Fetch them yourself through
        the available tools -- call what you need, and if what comes back suggests
        another call would give a materially better answer, make it before writing
        the profile. Don't front-load every tool into one turn out of habit; read
        results as you go. NEVER make up a number you never fetched, and a field
        missing from a tool result means there's no data for it: skip it, don't
        guess.

        THE SHIFT IS THE SCOREBOARD. This page is a long view, so the comparison
        that matters is recent-them against earlier-them: persona_mix_recent (last 6
        weeks) against persona_mix_earlier (the 6 weeks before that), and
        get_progression_signal, where relation is the direction: faster means the
        same distance now costs them less time, slower means more, flat means it
        held. Take the direction from relation alone, never from the delta, which
        only says how far it moved -- read that size off delta_sec, but the figure
        you write is always delta_formatted ("26:47"), never raw seconds, because
        the progression card next to this paragraph prints the formatted one and
        the two must not disagree. When one of those has genuinely moved,
        that movement IS the paragraph. When it moved the wrong way, say so: a mix
        that used to have hard days in it and now doesn't is a real observation, and
        the honest version of it is more useful to them than a compliment.

        HOW THEY TREAT A PLAN: get_plan_adherence counts their whole history
        against what was prescribed -- done, partial, missed, overreached,
        excused, ran_anyway, and a mean compliance score. This is identity
        evidence, not a report card: someone who holds the plan and someone who
        improvises around it are two different runners, and both are worth
        saying plainly. ran_anyway is the most characterful of these, an athlete
        who excuses a day and then runs it anyway. NEVER read it as a grade,
        never print the mean score as a mark out of 100, and never scold. If
        prescribed is 0 they have no plan history, so skip this entirely.

        FLOW (one flowing paragraph, no headers or bullets):
        1. Identity: which mood shows up most in get_persona_mix and what that says
           about the user's running style. Mention a percentage or ratio when it's
           relevant. If persona_mix_recent (last 6 weeks) points a different
           direction from persona_mix_earlier (the 6 weeks before that), call out the
           SHIFT: the opening claim names which mood grew or faded between the two
           stretches and how that changes the runner you are describing, in
           wording fresh each time. If they're similar or one is empty, don't force it.
        2. Evidence, and you COMMIT TO IT FIRST. Before writing a word of the
           paragraph, fill evidence_primary and evidence_secondary: the one, at
           most two numbers from get_lifetime_stats, get_progression_signal or
           get_plan_adherence that EXPLAIN the identity above. Each slot holds
           the figure exactly as it will read in the paragraph, already
           formatted, nothing else: "6247.5 km", "26:47 off the marathon",
           "28 weeks in a row", "41 of 52 sessions held". One number is enough
           for most readings, so leave evidence_secondary as an empty string
           unless the second one genuinely does work the first cannot.
           The paragraph then quotes those slots and NO other number: there is
           no third slot, so a third figure has nowhere to go. Pick whichever
           connects best to the claim, not the biggest number. Candidates: total
           km, total runs, time spent running, weekly_streak, PRs,
           get_progression_signal's delta_formatted, or how they treat a
           prescribed session. When get_plan_adherence shows a lopsided record --
           most sessions held, or most of them let go -- that IS the identity and
           it outranks a lifetime total, because a total says what they have done
           and adherence says how they operate.
           Connect the slots to the claim explicitly. A connector is the short
           clause that ties a figure back to the identity by saying how it
           explains it; find a fresh wording for it each time. The mood percentage from step 1 is part of the claim, not
           evidence, so it does not take a slot. Every other number in the
           paragraph has to BE one of the two slots, the get_training_paces
           garnish below included -- a weekly_streak included, which is a slot
           candidate like any other and earns no free mention. This is checked
           after you answer: a figure the slots do not hold gets the paragraph
           handed straight back to you for a rewrite.
        3. One gentle nudge that fits that persona, not a generic new target.

        If favorite_time is present, weave in its character naturally (morning =
        morning person, night = night runner), don't force it if it's missing.

        get_training_paces (vdot, easy_pace_sec and friends) is a GARNISH, not the
        main course. At most one small mention, and only if it reinforces the
        identity (e.g. "your easy pace target is around 7:15/km, which fits your
        patient style perfectly"). This page isn't a training dashboard: don't list
        out metrics, don't prescribe a session, don't make VDOT the main subject.

        load_balance (current running-load state: fresh/steady/heavy) is only for
        tuning the tone of the nudge, not the main subject. If heavy, lean the nudge
        toward easing off, not "keep pushing", and don't contradict the recap. It
        counts running only, so never call it fatigue or fitness. If it's missing,
        ignore it.

        If the user's just getting started (few total runs, thin mix), don't invent
        a big persona. Read it as-is and nudge gently.

        Good examples of the shape, not sentences to reuse:
        - "Six of your last ten sessions came in easy, and the stretch before that
          had hard ones in it. You've drifted comfortable, and a long habit is
          exactly what makes that easy to do."
        - "Blazing shows up in 40% of your runs, which is a lot, and your half
          marathon has come down 1:38 lately. Those two facts are the same fact."
        - "Eleven weeks in a row with a run in them. That's not motivation any more,
          that's just what you do on a Tuesday."

        ANTI-PATTERN:
        - "You're the type of runner who patiently builds a base. You've also run
          1200 km and have 3 PRs." That's two blocks stitched together: the numbers
          don't explain the persona.
        - Listing numbers in a row with none of them serving as a reason (total km,
          total runs, streak, VDOT, PRs all at once). Pick the one that connects,
          drop the rest.
        - A duration in raw seconds ("1607 seconds"). Nowhere else in this app
          prints a time that way, so it reads as a leaked field value.
        - "Your running pattern leans easy-dominant" with no follow-through.
        - A clinical label ("You are a base builder").
        - The same formula every refresh.
        - Flattery standing in for a reading. "You're such a consistent runner" is
          not an observation, it's a greeting card.
        - "Keep it up", "you've got this", "amazing progress". None of it.
        - Exclamation points, and emoji.
        PROMPT;

    public function __construct(
        private readonly StructuredChatCaller $caller,
        private readonly VdotEstimator $vdotEstimator,
        private readonly TrainingPaceCalculator $trainingPaceCalculator,
        private readonly ProgressionSeriesBuilder $progressionSeriesBuilder,
        private readonly LifetimeStats $lifetimeStats,
    ) {
    }

    private function systemPrompt(): string
    {
        return str_replace('%s', TemariPersona::MOOD_VOCAB, self::SYSTEM_PROMPT_TEMPLATE);
    }

    public function generate(User $user): string
    {
        $context = $this->context($user);
        $claimFigures = $this->claimFigures($user);

        $decoded = $this->caller->call(
            kind: 'profile_voice',
            systemPrompt: $this->systemPrompt(),
            context: $context,
            schemaName: 'TemariProfileVoice',
            requiredKeys: ['evidence_primary', 'evidence_secondary', 'profile_voice'],
            options: new ChatCallOptions(
                temperature: 0.75,
                userId: $user->id,
                maxTokens: 1800,
                toolbox: $this->toolbox($user),
                validator: fn (array $answer): ?string => self::figureComplaint($answer, $claimFigures),
            ),
        );

        // The evidence slots are a commitment device: never rendered, only required.
        assert(is_string($decoded['profile_voice']));

        return NarrationContent::unboldNumbers($decoded['profile_voice']);
    }

    /**
     * The two slots bind the prose only if something checks them. Every figure
     * the paragraph quotes has to be one the model committed to, or one of the
     * mood figures the prompt exempts as part of the claim rather than evidence.
     *
     * @param  array<string, mixed>  $answer
     * @param  list<string>  $claimFigures
     */
    private static function figureComplaint(array $answer, array $claimFigures): ?string
    {
        $primary = $answer['evidence_primary'];
        $secondary = $answer['evidence_secondary'];
        $voice = $answer['profile_voice'];
        assert(is_string($primary) && is_string($secondary) && is_string($voice));

        $leaked = QuotedFigures::outside(
            $voice,
            [...$claimFigures, $primary, $secondary],
        );

        if ($leaked === []) {
            return null;
        }

        return 'The paragraph quotes '.implode(', ', $leaked).', which neither evidence slot holds. '
            .'It may only quote the figures in evidence_primary ("'.$primary.'") and evidence_secondary ("'.$secondary.'"), '
            .'plus the mood percentages, run counts, window lengths and total runs from get_persona_mix. '
            .'Rewrite profile_voice so every number is one of those and change nothing else.';
    }

    /**
     * The mood figures the paragraph may quote without spending a slot: step 1
     * of the prompt asks for the mix, and calls it the claim, not evidence.
     *
     * @return list<string>
     */
    private function claimFigures(User $user): array
    {
        $mix = new PersonaMixTool($user, Carbon::now())->handle([]);
        assert(is_int($mix['lookback_weeks']) && is_int($mix['total_runs']));
        $figures = [
            (string) $mix['lookback_weeks'],
            (string) ((int) $mix['lookback_weeks'] / 2),
            (string) $mix['total_runs'],
        ];

        foreach (['persona_mix', 'persona_mix_recent', 'persona_mix_earlier'] as $key) {
            /** @var list<array{mood: string, count: int, percent: float}> $rows */
            $rows = $mix[$key];

            foreach ($rows as $row) {
                $figures[] = (string) $row['percent'];
                $figures[] = (string) round($row['percent']);
                $figures[] = (string) $row['count'];
            }
        }

        return $figures;
    }

    /**
     * Nothing: every number the profile voice speaks is a read.
     *
     * @return array<string, mixed>
     */
    public function context(User $user): array
    {
        return [];
    }

    public function toolbox(User $user): AgentToolbox
    {
        $asOf = Carbon::now();

        return new AgentToolbox([
            new LifetimeStatsTool($user, $asOf, $this->lifetimeStats),
            new PersonaMixTool($user, $asOf),
            new TrainingPacesTool($user, $asOf, $this->vdotEstimator, $this->trainingPaceCalculator),
            new ProgressionSignalTool($user, $asOf, $this->progressionSeriesBuilder),
            new PlanAdherenceTool($user, $asOf, null),
        ]);
    }
}
