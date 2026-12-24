<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('paints the boot shell for a signed-in athlete', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/inbox')
        ->assertOk()
        ->assertSee('id="boot-shell"', escape: false);
});

it('leaves the boot shell off guest pages', function (): void {
    $this->get('/login')
        ->assertOk()
        ->assertDontSee('id="boot-shell"', escape: false);
});

it('draws the top bar at the size of the real one, so nothing jumps when React takes over', function (): void {
    $bar = view('partials.boot-shell')->render();

    expect($bar)
        ->toContain('class="skeleton size-5.5 rounded-full"')
        ->toContain('class="flex size-11 items-center justify-center"')
        ->toContain('class="skeleton ml-1.5 size-8 rounded-full"');
});
