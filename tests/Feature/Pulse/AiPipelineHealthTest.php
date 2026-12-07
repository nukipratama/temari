<?php

declare(strict_types=1);

use App\Services\AI\GatewayBudgetPause;
use App\Services\AI\LlmConfigCircuitBreaker;
use App\Models\Activity;
use App\Livewire\Pulse\AiPipelineHealth;
use App\Models\AI\Analysis;
use App\Models\AI\TokenUsage;
use App\Models\User;
use App\Services\AI\CeilingOverride;
use App\Services\AI\AnalysisType;
use App\Services\AI\AnalysisStatus;
use App\Services\AI\RecapPeriod;
use App\Support\Numeric;
use App\Models\WeeklySnapshot;
use Illuminate\Support\Carbon;
use App\Support\Config\AppConfig;
use App\Support\Config\AppConfigKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('renders the status snapshot without error', function (): void {
    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('failed')
        ->assertSee('done');
});

it('shows the content-filter fallback trend line', function (): void {
    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('content-filter fallbacks: 0');
});

it('shows an ok health badge when no analysis has failed', function (): void {
    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('health: ok');
});

it('shows an alert health badge when an analysis has failed', function (): void {
    Analysis::factory()->failed('boom')->create([
        'subject_type' => Activity::class,
        'subject_id' => 7,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'attempts' => 3,
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('health: alert');
});

it('surfaces a recent failed analysis with its error', function (): void {
    Analysis::factory()->failed('upstream timed out')->create([
        'subject_type' => Activity::class,
        'subject_id' => 42,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'attempts' => 3,
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('Activity #42')
        ->assertSee('upstream timed out');
});

it('shows no dead-letter attention link when nothing is dead-lettered', function (): void {
    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertDontSee('/devtools/narration');
});

it('surfaces a dead-letter attention link when a failed analysis exhausted self-heal', function (): void {
    Analysis::factory()->failed('gave up')->create([
        'subject_type' => Activity::class,
        'subject_id' => 99,
        'analysis_type' => AnalysisType::PostRunSpeech,
        'attempts' => Analysis::MAX_SELF_HEAL_ATTEMPTS,
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('/devtools/narration');
});

it('surfaces the failed_jobs count', function (): void {
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => '{}',
        'exception' => 'boom',
        'failed_at' => now(),
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('Failed jobs');
});

it('shows AI generation as healthy by default', function (): void {
    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('healthy');
});

it('shows AI generation as paused by the kill-switch', function (): void {
    app(AppConfig::class)->set(AppConfigKey::AiEnabled, false);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('paused: kill switch off');
});

it('shows AI generation as paused on a spent tokengate budget', function (): void {
    app(GatewayBudgetPause::class)->trip();

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('paused: tokengate budget spent');
});

it('shows AI generation as paused when the gateway is unconfigured', function (): void {
    config(['llm.uri' => '', 'llm.api_key' => '']);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('paused: gateway unconfigured');
});

it('shows AI generation as paused when the config circuit breaker is tripped', function (): void {
    config(['llm.uri' => 'https://x.openai.azure.com/x', 'llm.api_key' => 'wrong-key']);

    // Three consecutive config/auth failures trip the breaker open.
    $breaker = app(LlmConfigCircuitBreaker::class);
    for ($i = 0; $i < 3; $i++) {
        $breaker->recordFailure();
    }

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('paused: check API key / base URL');
});

it('stays healthy when one athlete has spent their own ceiling, since nothing shared has stopped', function (): void {
    $user = User::factory()->create();
    config(['llm.daily_cost_ceiling_per_user' => 1.0]);

    // $2.50 spent today by this athlete, over their $1.00.
    TokenUsage::query()->create([
        'user_id' => $user->id,
        'kind' => 'briefing', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000_000, 'cost_usd' => 2.50, 'model' => 'gpt-4o', 'created_at' => now(),
    ]);

    // The ceiling is per athlete, so one of them running out is ordinary
    // operation rather than an incident the maintainer should be alerted to.
    // Their trip is still visible on /devtools/narration via CostCeilingLedger.
    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('healthy');
});

it('leaves app-wide spend to the tokengate dashboard in Grafana', function (): void {
    TokenUsage::query()->create([
        'user_id' => User::factory()->create()->id,
        'kind' => 'briefing', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000_000, 'cost_usd' => 2.50, 'model' => 'gpt-4o', 'created_at' => now(),
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertDontSee('app-wide');
});

it('measures the heaviest athlete today against the per-athlete ceiling', function (): void {
    config(['llm.daily_cost_ceiling_per_user' => 1.0]);

    $heavy = User::factory()->create();
    $light = User::factory()->create();

    TokenUsage::query()->create([
        'user_id' => $heavy->id,
        'kind' => 'briefing', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000_000, 'cost_usd' => 2.50, 'model' => 'gpt-4o', 'created_at' => now(),
    ]);
    TokenUsage::query()->create([
        'user_id' => $light->id,
        'kind' => 'briefing', 'prompt_tokens' => 1_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000, 'cost_usd' => 0.0025, 'model' => 'gpt-4o', 'created_at' => now(),
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSeeHtmlInOrder(['top athlete of $1.00', '>1</div>', 'athletes capped today'])
        ->assertDontSee('served rule-based');
});

it('does not count an athlete as capped while their raised ceiling for today still covers their spend', function (): void {
    config(['llm.daily_cost_ceiling_per_user' => 1.0]);
    $raised = User::factory()->create();
    app(CeilingOverride::class)->set($raised->id, 5.0);

    TokenUsage::query()->create([
        'user_id' => $raised->id,
        'kind' => 'briefing', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000_000, 'cost_usd' => 2.50, 'model' => 'gpt-4o', 'created_at' => now(),
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSeeHtmlInOrder(['top athlete of $1.00', '>0</div>', 'athletes capped today']);
});

it('does not count an athlete whose spend sits exactly on their ceiling, as the gate still lets them through', function (): void {
    config(['llm.daily_cost_ceiling_per_user' => 2.5]);

    TokenUsage::query()->create([
        'user_id' => User::factory()->create()->id,
        'kind' => 'briefing', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000_000, 'cost_usd' => 2.50, 'model' => 'gpt-4o', 'created_at' => now(),
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSeeHtmlInOrder(['top athlete of $2.50', '>0</div>', 'athletes capped today']);
});

it('counts an athlete capped by their ceiling for today even with no configured ceiling', function (): void {
    config(['llm.daily_cost_ceiling_per_user' => null]);
    $limited = User::factory()->create();
    app(CeilingOverride::class)->set($limited->id, 1.0);

    TokenUsage::query()->create([
        'user_id' => $limited->id,
        'kind' => 'briefing', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0,
        'total_tokens' => 1_000_000, 'cost_usd' => 2.50, 'model' => 'gpt-4o', 'created_at' => now(),
    ]);

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSeeHtmlInOrder(['top athlete, no ceiling', '>1</div>', 'athletes capped today']);
});

it('reports LLM latency percentiles from the usage rows', function (): void {
    foreach ([100, 200, 300, 400, 5000] as $latency) {
        TokenUsage::query()->create([
            'kind' => 'briefing', 'prompt_tokens' => 10, 'completion_tokens' => 10,
            'total_tokens' => 20, 'model' => 'gpt-4o', 'latency_ms' => $latency,
            'created_at' => now()->subMinutes(5),
        ]);
    }

    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('300ms')
        ->assertSee('400ms')
        ->assertSee('timed calls');
});

it('shows the ai queue depth and an unknown oldest job on a non-redis queue', function (): void {
    Livewire::test(AiPipelineHealth::class)
        ->assertOk()
        ->assertSee('ai queue')
        ->assertSee('waiting')
        ->assertSee('oldest job');
});

/** @param  array<string, mixed>  $attributes */
function pendingAnalysis(string $subjectType, int $subjectId, AnalysisType $type, array $attributes = []): void
{
    Analysis::factory()->create([
        'subject_type' => $subjectType,
        'subject_id' => $subjectId,
        'analysis_type' => $type,
        'status' => AnalysisStatus::Pending,
        ...$attributes,
    ]);
}

/** @return array<string, int> */
function nowCounts(): array
{
    $boxes = arrayOf(Livewire::test(AiPipelineHealth::class)->viewData('statusBoxes'));

    $counts = [];
    foreach ($boxes as $box) {
        $label = arrayOf($box)['label'];
        expect($label)->toBeString();
        assert(is_string($label));
        $counts[$label] = Numeric::int(arrayOf($box)['count']);
    }

    return $counts;
}

it('counts only rows the pipeline will act on now as pending, and parks an absent athlete\'s rows and unclosed recaps', function (): void {
    $active = User::factory()->create();
    $away = User::factory()->create(['last_seen_at' => Carbon::now()->subDays(30)]);
    $openWeekEnding = Carbon::today()->endOfWeek(Carbon::SUNDAY)->toDateString();

    pendingAnalysis(Activity::class, Activity::factory()->for($active)->create()->id, AnalysisType::PostRunSpeech);
    pendingAnalysis(WeeklySnapshot::class, WeeklySnapshot::factory()->for($active)->create(['week_ending' => RecapPeriod::lastClosedWeekEnding()])->id, AnalysisType::WeeklyRecap);
    pendingAnalysis(AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE, $active->id, AnalysisType::MonthlyRecap, ['discriminator' => RecapPeriod::lastClosedMonth()]);

    pendingAnalysis(Activity::class, Activity::factory()->for($away)->create()->id, AnalysisType::PostRunSpeech);
    pendingAnalysis(AnalysisType::PROFILE_VOICE_SUBJECT_TYPE, $away->id, AnalysisType::ProfileVoice, ['discriminator' => '2026-W43']);
    pendingAnalysis(WeeklySnapshot::class, WeeklySnapshot::factory()->for($active)->create(['week_ending' => $openWeekEnding])->id, AnalysisType::WeeklyRecap);
    pendingAnalysis(AnalysisType::MONTHLY_RECAP_SUBJECT_TYPE, $active->id, AnalysisType::MonthlyRecap, ['discriminator' => Carbon::today()->format('Y-m')]);

    expect(nowCounts())->toMatchArray(['pending' => 3, 'parked' => 4]);
});
