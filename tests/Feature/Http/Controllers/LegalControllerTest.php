<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\DataUseStatement;
use App\Support\LegalDocuments;
use App\Support\TrainingDisclaimer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;

uses(RefreshDatabase::class);

$routes = [
    'legal.terms' => 'terms',
    'legal.privacy' => 'privacy',
    'legal.training-disclaimer' => 'training-disclaimer',
];

it('serves every legal document to a signed-out stranger', function (string $route, string $slug): void {
    $this->get(route($route))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Legal/Document')
            ->where('slug', $slug)
            ->has('title')
            ->where('updated', mb_strtolower(Carbon::parse(LegalDocuments::UPDATED)->format('j M Y')))
            ->has('intro')
            ->has('summary')
            ->has('sections'));
})->with(collect($routes)->map(fn (string $slug, string $route): array => [$route, $slug])->values()->all());

it('does not bounce a signed-in user off the legal pages the way it does off login', function (): void {
    $this->actingAs(User::factory()->create())
        ->get(route('legal.privacy'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Legal/Document'));
});

it('permanently redirects the retired AI-use page to its section on privacy', function (): void {
    $this->get('/ai-use')->assertStatus(301)->assertRedirect('/privacy#'.LegalDocuments::NOTES_SECTION_ID);
});

it('renders the data-use wording from the shared statement', function (): void {
    $this->get(route('legal.privacy'))
        ->assertOk()
        ->assertInertia(function (Assert $page): void {
            $paragraphs = collect(arrayOf(arrayOf($page->toArray()['props'])['sections']))
                ->flatMap(fn (mixed $section): array => arrayOf(arrayOf($section)['paragraphs']));

            foreach (DataUseStatement::points(pointToPrivacyPolicy: false) as $point) {
                expect($paragraphs)->toContain($point);
            }
        });
});

it('renders the same not-medical-advice wording the plan tab uses', function (): void {
    $this->get(route('legal.training-disclaimer'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('intro', TrainingDisclaimer::TEXT));
});
