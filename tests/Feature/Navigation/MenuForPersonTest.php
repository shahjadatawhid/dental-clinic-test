<?php

use App\Enums\RoleName;
use App\Models\Doctor;
use App\Models\User;
use App\Navigation\Menu;

/*
 * Test plan P1-a / P1-b: the menu says who is signed in, and the doctors' queue page is
 * "My queue" for a doctor but "Doctor queues" for staff who pick a doctor there.
 */
beforeEach(fn () => $this->artisan('app:sync-permissions'));

function labels(User $user): array
{
    return collect(Menu::for($user))->flatMap(fn ($s) => array_map(fn ($i) => $i->label, $s['items']))->all();
}

it('calls the queue page "My queue" for a doctor and "Doctor queues" for others', function () {
    $doctorLogin = User::factory()->withRole(RoleName::Doctor)->create();
    Doctor::factory()->create()->staff->forceFill(['user_id' => $doctorLogin->id])->save();
    $manager = User::factory()->withRole(RoleName::Manager)->create();

    expect(labels($doctorLogin))->toContain('My queue')->not->toContain('Doctor queues')
        ->and(labels($manager))->toContain('Doctor queues')->not->toContain('My queue');

    $this->actingAs($manager)->get(route('appointments.my-queue'))->assertOk()->assertSee('Doctor queues');
});

it('shows the role of whoever is signed in', function () {
    $user = User::factory()->withRole(RoleName::Receptionist)->create();
    $user->assignRole(RoleName::Accountant->value);

    $this->actingAs($user)->get(route('dashboard'))->assertOk()
        ->assertSee(RoleName::Receptionist->label())->assertSee(RoleName::Accountant->label());
});
