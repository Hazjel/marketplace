<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * PUT /api/profile/settings validates every preference value with a
 * `<field>.*` boolean wildcard. The repository drops unknown preference
 * names before saving, so a 200 or an unchanged row alone cannot show that
 * validation ran: each rejected request also carries a valid change that
 * must not be stored.
 */
class ProfileSettingsValidationTest extends TestCase
{
    use RefreshDatabase;

    private const NOTIFICATION_PREFS = [
        'order_updates' => true,
        'review_reminders' => true,
        'promotions' => true,
        'price_drops' => true,
        'newsletter' => false,
        'new_messages' => true,
    ];

    private const PRIVACY_PREFS = [
        'profile_visible' => true,
        'show_online_status' => true,
        'show_purchase_history' => false,
    ];

    private function user(): User
    {
        return User::factory()->create([
            'notification_prefs' => self::NOTIFICATION_PREFS,
            'privacy_prefs' => self::PRIVACY_PREFS,
        ]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function invalidValues(): array
    {
        return [
            'notification pref, known name' => ['notification_prefs', 'promotions', 'newsletter'],
            'notification pref, empty key' => ['notification_prefs', 'promotions', ''],
            'privacy pref, known name' => ['privacy_prefs', 'profile_visible', 'show_purchase_history'],
            'privacy pref, empty key' => ['privacy_prefs', 'profile_visible', ''],
        ];
    }

    #[DataProvider('invalidValues')]
    public function test_non_boolean_preference_is_rejected_and_nothing_is_stored(
        string $field,
        string $validKey,
        string $invalidKey,
    ): void {
        $user = $this->user();

        $this->actingAs($user)->putJson('/api/profile/settings', [
            // A valid change rides along: it must not be saved either.
            $field => [$validKey => false, $invalidKey => 'not-a-boolean'],
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors("{$field}.{$invalidKey}");

        $user->refresh();
        $this->assertEquals(self::NOTIFICATION_PREFS, $user->notification_prefs);
        $this->assertEquals(self::PRIVACY_PREFS, $user->privacy_prefs);
    }

    public function test_boolean_preferences_are_saved(): void
    {
        $user = $this->user();

        $this->actingAs($user)->putJson('/api/profile/settings', [
            'notification_prefs' => ['promotions' => false],
            'privacy_prefs' => ['profile_visible' => false],
        ])
            ->assertOk()
            ->assertJsonPath('data.notification_prefs.promotions', false)
            ->assertJsonPath('data.privacy_prefs.profile_visible', false);

        $user->refresh();
        $this->assertEquals(['promotions' => false] + self::NOTIFICATION_PREFS, $user->notification_prefs);
        $this->assertEquals(['profile_visible' => false] + self::PRIVACY_PREFS, $user->privacy_prefs);
    }
}
