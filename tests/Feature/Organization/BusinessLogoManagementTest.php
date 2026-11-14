<?php

namespace Tests\Feature\Organization;

use App\Domains\Organization\Models\Business;
use App\Domains\Organization\Models\BusinessUser;
use App\Domains\Organization\Services\BusinessContextService;
use App\Domains\Organization\Services\BusinessLogoImageProcessor;
use App\Domains\Receipt\Models\Receipt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BusinessLogoManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_uses_gd_for_versioned_logos_and_fails_closed_without_it(): void
    {
        Storage::fake('public');
        [$business] = $this->authorizedBusiness();

        if (! app(BusinessLogoImageProcessor::class)->supports('image/png')) {
            $this->postJson('/api/businesses/current/logo', [
                'logo' => $this->png('first.png'),
            ])->assertStatus(503);

            $this->assertNull($business->fresh()->logo);

            return;
        }

        $first = $this->postJson('/api/businesses/current/logo', [
            'logo' => $this->png('first.png'),
        ])->assertOk()->assertJsonPath('success', true);

        $firstPath = $business->fresh()->logo;
        $this->assertStringStartsWith('business-logos/'.$business->id.'/', $firstPath);
        Storage::disk('public')->assertExists($firstPath);
        $this->assertStringContainsString('/storage/'.$firstPath, $first->json('data.logo'));

        $second = $this->postJson('/api/businesses/current/logo', [
            'logo' => $this->png('second.png'),
        ])->assertOk();

        $secondPath = $business->fresh()->logo;
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertExists($firstPath);
        Storage::disk('public')->assertExists($secondPath);
        $this->assertStringContainsString($secondPath, $second->json('data.logo'));

        $this->deleteJson('/api/businesses/current/logo')
            ->assertOk()->assertJsonPath('data.logo', null);
        $this->assertNull($business->fresh()->logo);
        Storage::disk('public')->assertExists($secondPath);
    }

    public function test_logo_validation_rejects_oversized_spoofed_and_oversized_dimensions(): void
    {
        Storage::fake('public');
        [$business] = $this->authorizedBusiness();

        $this->postJson('/api/businesses/current/logo', [
            'logo' => UploadedFile::fake()->create('large.png', 2049, 'image/png'),
        ])->assertUnprocessable()->assertJsonValidationErrors('logo');

        $this->postJson('/api/businesses/current/logo', [
            'logo' => UploadedFile::fake()->createWithContent('spoof.png', 'not an image'),
        ])->assertUnprocessable()->assertJsonValidationErrors('logo');

        $this->postJson('/api/businesses/current/logo', [
            'logo' => UploadedFile::fake()->createWithContent(
                'vector.svg',
                '<svg xmlns="http://www.w3.org/2000/svg"/>'
            ),
        ])->assertUnprocessable()->assertJsonValidationErrors('logo');

        $this->postJson('/api/businesses/current/logo', [
            'logo' => UploadedFile::fake()->create('archive.zip', 8, 'application/zip'),
        ])->assertUnprocessable()->assertJsonValidationErrors('logo');

        $this->postJson('/api/businesses/current/logo', [
            'logo' => UploadedFile::fake()->createWithContent(
                'wide.png',
                $this->pngBytes(2049, 1)
            ),
        ])->assertUnprocessable()->assertJsonValidationErrors('logo');

        $this->assertNull($business->fresh()->logo);
    }

    public function test_malformed_image_is_rejected_or_upload_fails_closed_without_a_decoder(): void
    {
        Storage::fake('public');
        $this->authorizedBusiness();

        $response = $this->postJson('/api/businesses/current/logo', [
            'logo' => UploadedFile::fake()->createWithContent(
                'malformed.png',
                $this->pngBytes(1, 1, 'not-a-deflate-stream')
            ),
        ]);

        if (app(BusinessLogoImageProcessor::class)->supports('image/png')) {
            $response->assertUnprocessable()->assertJsonValidationErrors('logo');
        } else {
            $response->assertStatus(503);
        }
    }

    public function test_gd_reencoding_strips_png_text_metadata(): void
    {
        $processor = app(BusinessLogoImageProcessor::class);
        if (! $processor->supports('image/png')) {
            $this->markTestSkipped('GD PNG decoding is unavailable in this PHP runtime.');
        }

        $file = UploadedFile::fake()->createWithContent(
            'metadata.png',
            $this->pngBytes(1, 1, metadata: true)
        );
        $processed = $processor->reencode($file, 'image/png');

        $this->assertStringNotContainsString('tEXt', $processed);
        $this->assertStringNotContainsString('sensitive-logo-metadata', $processed);
    }

    public function test_removing_current_logo_preserves_file_referenced_by_historical_receipts(): void
    {
        Storage::fake('public');
        [$business, $user] = $this->authorizedBusiness();
        $path = 'business-logos/'.$business->id.'/'.\Illuminate\Support\Str::uuid().'.png';
        Storage::disk('public')->put($path, $this->pngBytes(1, 1));
        $business->forceFill(['logo' => $path])->save();
        $logoUrl = Storage::disk('public')->url($path);

        $this->deleteJson('/api/businesses/current/logo')->assertOk();

        $this->assertNull($business->fresh()->logo);
        Storage::disk('public')->assertExists($path);

        $snapshot = [
            'business' => ['name' => 'Historical shop', 'logo' => $logoUrl],
            'receipt' => ['number' => 'HIST-0001'],
            'sale' => [],
            'items' => [],
            'payments' => [],
        ];
        $receipt = new Receipt([
            'receipt_number' => 'HIST-0001',
            'snapshot' => $snapshot,
        ]);
        $html = view('receipts.show', [
            'receipt' => $receipt,
            'snapshot' => $snapshot,
            'format' => '80mm',
            'verificationQrSvg' => null,
        ])->render();

        $this->assertStringContainsString('<img src="'.$logoUrl.'"', $html);
    }

    public function test_logo_management_requires_authentication_business_membership_and_permission(): void
    {
        Storage::fake('public');
        $this->postJson('/api/businesses/current/logo', [
            'logo' => $this->png('unauthenticated.png'),
        ])->assertUnauthorized();

        [$business, $user] = $this->authorizedBusiness();
        app(BusinessContextService::class)->set($user, $business);
        $this->actingAs($user);
        $user->syncRoles([]);

        $this->actingAs($user)->postJson('/api/businesses/current/logo', [
            'logo' => $this->png('forbidden.png'),
        ])->assertForbidden();
    }

    public function test_business_header_cannot_upload_a_logo_for_a_non_member_business(): void
    {
        Storage::fake('public');
        [$business] = $this->authorizedBusiness();
        $otherBusiness = Business::factory()->create();

        $this->withHeader('X-Business-ID', $otherBusiness->id)
            ->postJson('/api/businesses/current/logo', [
                'logo' => $this->png('cross-business.png'),
            ])
            ->assertForbidden();

        $this->assertNull($otherBusiness->fresh()->logo);
        Storage::disk('public')->assertDirectoryEmpty('business-logos/'.$otherBusiness->id);
    }

    public function test_business_resource_serializes_logo_as_public_url(): void
    {
        Storage::fake('public');
        [$business, $user] = $this->authorizedBusiness();
        $path = 'business-logos/'.$business->id.'/logo.png';
        Storage::disk('public')->put($path, 'public image bytes');
        $business->forceFill(['logo' => $path])->save();

        app(BusinessContextService::class)->set($user, $business);
        $this->actingAs($user)->getJson('/api/businesses/current')
            ->assertOk()
            ->assertJsonPath('data.logo', Storage::disk('public')->url($path));

        $this->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('business.logo', Storage::disk('public')->url($path));
    }

    /** @return array{Business, User} */
    private function authorizedBusiness(): array
    {
        $business = Business::factory()->create();
        $user = User::factory()->create();

        BusinessUser::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'status' => 'active',
            'joined_at' => now(),
        ]);

        setPermissionsTeamId($business->id);
        $permission = Permission::firstOrCreate([
            'name' => 'business.update',
            'guard_name' => 'web',
        ]);
        $role = Role::firstOrCreate([
            'name' => 'Owner',
            'guard_name' => 'web',
            'team_id' => $business->id,
        ]);
        $role->syncPermissions([$permission]);
        $user->assignRole($role);

        app(BusinessContextService::class)->set($user, $business);
        $this->actingAs($user);

        return [$business, $user];
    }

    private function png(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->pngBytes(1, 1));
    }

    private function pngBytes(
        int $width,
        int $height,
        ?string $idat = null,
        bool $metadata = false
    ): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        };
        $pixels = str_repeat("\0".str_repeat("\0", $width * 4), $height);

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNC5', $width, $height, 8, 6, 0, 0, 0))
            .($metadata ? $chunk('tEXt', "Comment\0sensitive-logo-metadata") : '')
            .$chunk('IDAT', $idat ?? gzcompress($pixels))
            .$chunk('IEND', '');
    }
}
