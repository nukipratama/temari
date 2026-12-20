<?php

declare(strict_types=1);

use App\Console\Commands\AI\NarrationEvalChecks;
use App\Console\Commands\AI\NarrationEvalFixtures;
use App\Models\Activity;
use App\Models\ActivityDetail;
use App\Models\User;
use App\Services\AI\StructuredChatCaller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OpenAI\Testing\ClientFake;

uses(RefreshDatabase::class);

function evalRun(User $user, Carbon $on, int $elapsedSec, bool $heartRate = true): ActivityDetail
{
    $activity = Activity::factory()->for($user)->create();

    return ActivityDetail::factory()->for($activity)->create([
        'start_date_local' => $on,
        'distance' => 8000.0,
        'moving_time' => $elapsedSec,
        'elapsed_time' => $elapsedSec,
        'has_heartrate' => $heartRate,
        'average_heartrate' => $heartRate ? 150.0 : null,
    ]);
}

it('offers the three kinds', function (): void {
    expect(NarrationEvalFixtures::KINDS)->toBe(['briefing_mascot_voice', 'post_run_speech', 'profile_voice']);
});

it('picks the runs furthest from their baseline for the post-run story', function (): void {
    $demo = User::factory()->demo()->create();
    foreach ([20, 18, 16, 14, 12, 10] as $daysAgo) {
        evalRun($demo, Carbon::now()->subDays($daysAgo), 2880);
    }
    evalRun($demo, Carbon::now()->subDays(5), 2400);
    evalRun($demo, Carbon::now()->subDays(3), 3800);

    $fixtures = collect(app(NarrationEvalFixtures::class)->for($demo, ['post_run_speech']))->keyBy('name');

    expect($fixtures->keys()->all())->toBe(['faster_than_past_you', 'slower_than_past_you', 'no_heart_rate']);

    DB::beginTransaction();
    $faster = nonNull((nonNull($fixtures->get('faster_than_past_you'))->build)());
    $slower = nonNull((nonNull($fixtures->get('slower_than_past_you'))->build)());
    $noHr = nonNull((nonNull($fixtures->get('no_heart_rate'))->build)());
    DB::rollBack();

    expect($faster['direction']['required'])->not->toBe([])
        ->and($slower['direction']['required'])->not->toBe([])
        ->and($faster['direction'])->not->toBe($slower['direction'])
        ->and($noHr['direction']['forbidden'])->not->toBe([]);
});

it('skips a post-run story fixture the history cannot support', function (): void {
    $demo = User::factory()->demo()->create();

    $fixtures = collect(app(NarrationEvalFixtures::class)->for($demo, ['post_run_speech']))->keyBy('name');

    DB::beginTransaction();
    $case = nonNull($fixtures->get('faster_than_past_you'))->build->__invoke();
    DB::rollBack();

    expect($case)->toBeNull();
});

it('strips heart rate from the no heart rate run inside the transaction only', function (): void {
    $demo = User::factory()->demo()->create();
    $run = evalRun($demo, Carbon::now()->subDay(), 2880);
    $run->update(['stream_summary' => [
        'time_in_zone_pct' => ['Z2' => 80],
        'easy_cap_bpm' => 150,
        'pace_variability_sec' => 4.2,
        'per_km' => [['km' => 1, 'pace' => '6:00', 'avg_hr' => 148]],
    ]]);
    $fixtures = collect(app(NarrationEvalFixtures::class)->for($demo, ['post_run_speech']))->keyBy('name');

    DB::beginTransaction();
    nonNull($fixtures->get('no_heart_rate'))->build->__invoke();
    $during = nonNull($run->fresh());
    DB::rollBack();

    expect($during->has_heartrate)->toBeFalse()
        ->and($during->streamSummary())->toEqual(['pace_variability_sec' => 4.2, 'per_km' => [['km' => 1, 'pace' => '6:00']]])
        ->and(nonNull($run->fresh())->has_heartrate)->toBeTrue()
        ->and(nonNull($run->fresh())->streamSummary())->toHaveKey('time_in_zone_pct');
});

it('builds the post run briefing against a run logged today', function (): void {
    $demo = User::factory()->demo()->create();
    $fixtures = collect(app(NarrationEvalFixtures::class)->for($demo, ['briefing_mascot_voice']))->keyBy('name');

    expect($fixtures->keys()->all())->toBe(['hit_easy_today', 'too_hard_easy_today']);

    DB::beginTransaction();
    $case = nonNull($fixtures->get('too_hard_easy_today'))->build->__invoke();
    $ranToday = data_get($case, 'evidence.ran_today');
    DB::rollBack();

    expect($ranToday)->toBeTrue();
});

it('hands the post run briefing to the eval as a plain headline over its body', function (): void {
    $demo = User::factory()->demo()->create();
    $client = new ClientFake([fakeLlmResponse(json_encode(['reading' => 'just_ran', 'title' => '8.0 km done as planned.', 'body' => 'Recovery is the rest of the day.', 'session_type' => 'rest'], JSON_THROW_ON_ERROR))]);
    app()->instance(StructuredChatCaller::class, fakeStructuredCaller($client));
    $fixtures = collect(app(NarrationEvalFixtures::class)->for($demo, ['briefing_mascot_voice']))->keyBy('name');

    DB::beginTransaction();
    $case = nonNull($fixtures->get('hit_easy_today'))->build->__invoke();
    $generate = data_get($case, 'generate');
    assert($generate instanceof Closure);
    $text = $generate();
    DB::rollBack();

    expect($text)->toBe("8.0 km done as planned.\n\nRecovery is the rest of the day.");
});

it('derives the load direction from the evidence the model reads', function (): void {
    expect(NarrationEvalFixtures::loadDirection(['get_training_load' => ['training_load' => ['load_balance' => 'heavy']]])['forbidden'])
        ->toContain('\\bfresh\\b')
        ->and(NarrationEvalFixtures::loadDirection(['get_training_load' => ['training_load' => ['load_balance' => 'fresh']]])['forbidden'])
        ->toContain('\\bheavy\\b')
        ->and(NarrationEvalFixtures::loadDirection([])['forbidden'])->toBe([NarrationEvalFixtures::RETIRED_LOAD_NAMES]);
});

it('builds the profile voice with the progression direction', function (): void {
    $demo = User::factory()->demo()->create();
    $fixtures = app(NarrationEvalFixtures::class)->for($demo, ['profile_voice']);

    expect($fixtures)->toHaveCount(1)
        ->and($fixtures[0]->name)->toBe('progression_direction');
});

it('lets pace drift and an incidental off the through while catching heart rate and off-pace wording', function (): void {
    $demo = User::factory()->demo()->create();
    foreach ([20, 18, 16, 14, 12, 10] as $daysAgo) {
        evalRun($demo, Carbon::now()->subDays($daysAgo), 2880);
    }
    evalRun($demo, Carbon::now()->subDays(5), 2400);
    $fixtures = collect(app(NarrationEvalFixtures::class)->for($demo, ['post_run_speech']))->keyBy('name');

    DB::beginTransaction();
    $faster = nonNull((nonNull($fixtures->get('faster_than_past_you'))->build)())['direction'];
    $noHr = nonNull((nonNull($fixtures->get('no_heart_rate'))->build)())['direction'];
    DB::rollBack();

    $direction = static fn (string $text, array $known): ?string => NarrationEvalChecks::run($text, [], $known)['direction'];

    expect($direction('you let it drift a touch late, and that is fine.', $noHr))->toBeNull()
        ->and($direction('your heart rate stayed low.', $noHr))->toContain('heart rate')
        ->and($direction('cardiac drift crept in.', $noHr))->toContain('cardiac')
        ->and($direction('faster from the moment you pushed off the line.', $faster))->toBeNull()
        ->and($direction('faster early, then slower than your usual pace late.', $faster))->toContain('slower than your')
        ->and($direction('faster early, then well off your usual pace.', $faster))->toContain('off your usual')
        ->and($direction('faster early, then off the pace late.', $faster))->toContain('off the pace');
});
