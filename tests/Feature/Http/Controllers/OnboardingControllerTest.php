<?php

declare(strict_types=1);

use App\Actions\AI\RequestTodaysBriefing;
use App\Jobs\AI\AnalyzeBriefingMascotVoiceJob;
use Illuminate\Database\Eloquent\Collection;
use App\Models\AI\Analysis;
use App\Models\RaceGoal;
use App\Models\TelegramConnection;
use App\Models\TrainingPreference;
use App\Models\User;
use App\Services\AI\AnalysisType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

/** @return Collection<int, Analysis> */
function briefingRowsFor(User $user): Collection
{
    return Analysis::query()
        ->where('subject_type', AnalysisType::BRIEFING_SUBJECT_TYPE)
        ->where('subject_id', $user->id)
        ->where('analysis_type', AnalysisType::BriefingMascotVoice)
        ->where('discriminator', Carbon::today()->toDateString())
        ->get();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function onboardingGoalPayload(array $overrides = []): array
{
    return [
        'race_date' => now()->addWeeks(12)->toDateString(),
        'distance_m' => 10_000,
        'goal_time_sec' => 3_000,
        'name' => 'Jakarta 10K',
        ...$overrides,
    ];
}

it('shows the wizard to a user who has not onboarded', function (): void {
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)->get('/onboarding')
        ->assertSuccessful()
        ->assertInertia(fn (Assert $page) => $page->component('Onboarding/Index'));
});

it('hands the nudge step a Telegram deep link for this account', function (): void {
    config(['services.telegram.bot_username' => 'temari_bot']);
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)->get('/onboarding')
        ->assertInertia(fn (Assert $page) => $page
            ->where('telegramConnectUrl', fn (string $url): bool => str_starts_with($url, 'https://t.me/temari_bot?start='))
            ->etc());
});

it('offers no Telegram link when the bot is unconfigured', function (): void {
    config(['services.telegram.bot_username' => '']);
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)->get('/onboarding')
        ->assertInertia(fn (Assert $page) => $page->where('telegramConnectUrl', null)->etc());
});

it('offers no Telegram link to an account already linked to the bot', function (): void {
    config(['services.telegram.bot_username' => 'temari_bot']);
    $user = User::factory()->needsOnboarding()->create();
    TelegramConnection::factory()->for($user)->create();

    $this->actingAs($user)->get('/onboarding')
        ->assertInertia(fn (Assert $page) => $page->where('telegramConnectUrl', null)->etc());
});

it('offers no Telegram link to the demo account', function (): void {
    config(['services.telegram.bot_username' => 'temari_bot']);
    $user = User::factory()->needsOnboarding()->create(['is_demo' => true]);

    $this->actingAs($user)->get('/onboarding')
        ->assertInertia(fn (Assert $page) => $page->where('telegramConnectUrl', null)->etc());
});

it('never redirects an already-onboarded user back into the wizard, and lets them reach the rest of the app', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/onboarding')->assertRedirect(route('dashboard'));
    $this->actingAs($user)->get('/')->assertSuccessful();
});

it('sends an already-onboarded user home from a replayed wizard submit, changing nothing', function (): void {
    $onboardedAt = Carbon::now()->subWeek()->startOfSecond();
    $user = User::factory()->create(['onboarded_at' => $onboardedAt]);
    $this->mock(RequestTodaysBriefing::class)->shouldNotReceive('atSignup');

    $this->actingAs($user)
        ->post('/onboarding', onboardingGoalPayload())
        ->assertRedirect(route('dashboard'))
        ->assertSessionMissing('success');

    expect(RaceGoal::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($user->refresh()->onboarded_at?->equalTo($onboardedAt))->toBeTrue();
});

it('redirects an unboarded user away from the rest of the app back to the wizard, but lets them subscribe to push and log out', function (): void {
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)->get('/')->assertRedirect(route('onboarding.show'));
    $this->actingAs($user)->get('/history')->assertRedirect(route('onboarding.show'));

    $this->actingAs($user)
        ->postJson(route('push.subscribe'), [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/onboarding',
            'keys' => ['p256dh' => 'p256dh-key', 'auth' => 'auth-token'],
        ])
        ->assertNoContent();

    $this->actingAs($user)->post(route('auth.logout'))->assertRedirect(route('login'));
});

it('marks the user onboarded and skips the goal and preferences steps when no fields are submitted', function (): void {
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)
        ->post('/onboarding')
        ->assertRedirect(route('dashboard'))
        ->assertSessionHas('success');

    expect($user->refresh()->onboarded_at)->not->toBeNull()
        ->and(RaceGoal::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and(TrainingPreference::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('creates a race and marks the user onboarded when the goal step is filled in', function (): void {
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)
        ->post('/onboarding', onboardingGoalPayload())
        ->assertRedirect(route('dashboard'));

    $race = nonNull(RaceGoal::query()->where('user_id', $user->id)->active()->first());
    expect($race->distance_m)->toBe(10_000)
        ->and($race->goal_time_sec)->toBe(3_000)
        ->and($race->name)->toBe('Jakarta 10K')
        ->and($user->refresh()->onboarded_at)->not->toBeNull();
});

it('creates a training_preferences row when the preferences step is filled in', function (): void {
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)
        ->post('/onboarding', [
            'experience_level' => 'new_to_running',
            'sessions_per_week' => 3,
            'run_days' => [1, 3, 5],
            'long_run_day' => 5,
        ])
        ->assertRedirect(route('dashboard'));

    $preference = nonNull(TrainingPreference::query()->where('user_id', $user->id)->first());
    expect($preference->sessions_per_week)->toBe(3)
        ->and($preference->run_days)->toBe([1, 3, 5])
        ->and($user->refresh()->onboarded_at)->not->toBeNull();
});

it('ignores the removed goal type from a wizard opened before the deploy', function (string $goalType): void {
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)
        ->post('/onboarding', ['sessions_per_week' => 3, 'goal_type' => $goalType])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'));

    $preference = nonNull(TrainingPreference::query()->where('user_id', $user->id)->first());
    expect($preference->sessions_per_week)->toBe(3)
        ->and($user->refresh()->onboarded_at)->not->toBeNull();
})->with(['an old option' => 'race', 'an unknown value' => 'glory']);

it('saves no preferences when the removed goal type was the only answer', function (): void {
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)
        ->post('/onboarding', ['goal_type' => 'base'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard'));

    expect(TrainingPreference::query()->where('user_id', $user->id)->exists())->toBeFalse()
        ->and($user->refresh()->onboarded_at)->not->toBeNull();
});

// Before this, today's briefing was staged only by the 00:01 kickoff, so an
// account created at any other hour met an empty Today card until midnight.
it('asks for today\'s briefing when the wizard is finished', function (): void {
    Bus::fake();
    // backfilled_at set: the Strava backfill already landed by the time the
    // wizard finishes, so the request is not held (RequestTodaysBriefingTest
    // covers the hold itself).
    $user = User::factory()->needsOnboarding()->create(['backfilled_at' => Carbon::now()]);

    $this->actingAs($user)->post('/onboarding')->assertRedirect(route('dashboard'));

    expect(briefingRowsFor($user))->toHaveCount(1);
    Bus::assertDispatchedTimes(AnalyzeBriefingMascotVoiceJob::class, 1);
});

it('hands the finished wizard to the signup briefing request', function (): void {
    $user = User::factory()->needsOnboarding()->create();
    $this->mock(RequestTodaysBriefing::class)
        ->shouldReceive('atSignup')
        ->once()
        ->withArgs(fn (User $asked): bool => $asked->is($user));

    $this->actingAs($user)->post('/onboarding')->assertRedirect(route('dashboard'));
});

it('rejects a partial goal submission and does not onboard the user', function (): void {
    $user = User::factory()->needsOnboarding()->create();

    $this->actingAs($user)
        ->post('/onboarding', onboardingGoalPayload(['distance_m' => null]))
        ->assertSessionHasErrors('distance_m');

    expect($user->refresh()->onboarded_at)->toBeNull()
        ->and(RaceGoal::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('answers the 11th wizard submit within a minute with 429', function (): void {
    $user = User::factory()->needsOnboarding()->create();

    foreach (range(1, 10) as $attempt) {
        $this->actingAs($user)->postJson('/onboarding', onboardingGoalPayload(['distance_m' => null]))->assertUnprocessable();
    }

    $this->actingAs($user)->postJson('/onboarding', onboardingGoalPayload(['distance_m' => null]))->assertTooManyRequests();
});
