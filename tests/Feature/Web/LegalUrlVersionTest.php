<?php

namespace Tests\Feature\Web;

use App\Models\Gym;
use App\Models\GymLegalUrl;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Covers the version label of legal texts that the consent log of online
 * contracts refers to.
 */
class LegalUrlVersionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function version_and_valid_from_are_stored(): void
    {
        [$owner, $gym] = $this->ownerWithGym();

        $this->actingAs($owner)
            ->postJson(route('settings.legal-urls.store'), [
                'type' => GymLegalUrl::TYPE_TERMS_AND_CONDITIONS,
                'url' => 'https://www.studio.example/agb',
                'version' => '2026-01',
                'valid_from' => '2026-01-15',
            ])
            ->assertOk()
            ->assertJsonPath('legal_url.version', '2026-01')
            ->assertJsonPath('legal_url.valid_from', '2026-01-15')
            ->assertJsonPath('legal_url.version_label', '2026-01');

        $legalUrl = GymLegalUrl::where('gym_id', $gym->id)->sole();
        $this->assertSame('2026-01', $legalUrl->versionLabel());
    }

    #[Test]
    public function without_a_label_the_version_follows_the_last_change(): void
    {
        [$owner] = $this->ownerWithGym();

        $this->actingAs($owner)
            ->postJson(route('settings.legal-urls.store'), [
                'type' => GymLegalUrl::TYPE_PRIVACY_POLICY,
                'url' => 'https://www.studio.example/datenschutz',
            ])
            ->assertOk()
            ->assertJsonPath('legal_url.version', null);

        $this->assertMatchesRegularExpression('/^auto-\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', GymLegalUrl::sole()->versionLabel());
    }

    #[Test]
    public function an_overlong_version_is_rejected(): void
    {
        [$owner] = $this->ownerWithGym();

        $this->actingAs($owner)
            ->postJson(route('settings.legal-urls.store'), [
                'type' => GymLegalUrl::TYPE_TERMS_AND_CONDITIONS,
                'url' => 'https://www.studio.example/agb',
                'version' => str_repeat('x', 51),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('version');
    }

    /**
     * @return array{0: User, 1: Gym}
     */
    private function ownerWithGym(): array
    {
        $role = Role::factory()->create(['name' => 'Gym Owner', 'slug' => 'owner']);
        $owner = User::factory()->create(['role_id' => $role->id]);
        $gym = Gym::factory()->create(['owner_id' => $owner->id]);
        $owner->update(['current_gym_id' => $gym->id]);

        return [$owner->fresh(), $gym];
    }
}
