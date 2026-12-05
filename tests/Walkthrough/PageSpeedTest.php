<?php

use App\Enums\RoleName;
use App\Models\User;
use App\Navigation\Menu;
use Database\Seeders\DevUsersSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/*
 * Test plan 15.4 on the QA database: how long each menu page takes to build, so slow
 * screens show up before staff notice them. Prints every page over half a second.
 */
uses(TestCase::class, DatabaseTransactions::class);

it('builds every menu page quickly on a clinic-sized database', function () {
    $owner = User::query()->where('email', DevUsersSeeder::emailFor(RoleName::Owner))->firstOrFail();
    $this->actingAs($owner);
    // Warm up: the first visit to each page compiles its templates once; staff only pay that
    // after an update. What matters is every visit after it.
    foreach (Menu::for($owner) as $section) {
        foreach ($section['items'] as $item) {
            $this->get($item->url());
        }
    }

    $slow = [];
    foreach (Menu::for($owner) as $section) {
        foreach ($section['items'] as $item) {
            $start = microtime(true);
            $this->get($item->url())->assertOk();
            $ms = (int) round((microtime(true) - $start) * 1000);
            if ($ms > 500) {
                $slow[$item->label] = $ms;
            }
        }
    }
    arsort($slow);
    fwrite(STDERR, "\n  Pages over 0.5 s: ".json_encode($slow, JSON_PRETTY_PRINT)."\n");

    expect(max($slow ?: [0]))->toBeLessThan(3000);
});
