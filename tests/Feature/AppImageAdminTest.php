<?php

namespace Tests\Feature;

use App\Http\Controllers\Backend\AppImageController;
use App\Models\AppImage;
use App\Models\Core\Auth\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Tests\CreatesApplication;

/**
 * Admin → App Images: staff upload, replace and remove the photos the
 * customer app shows. Uses DatabaseTransactions on the local database.
 */
class AppImageAdminTest extends BaseTestCase
{
    use CreatesApplication;
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        // The local database has no roles, so allow the permission check here;
        // the routes still need a signed-in user and the view_warehouse gate.
        $this->admin = User::query()->forceCreate([
            'first_name' => 'App', 'last_name' => 'Images',
            'email' => 'app-images-' . uniqid() . '@example.test',
            'password' => bcrypt('secret-' . uniqid()), 'status' => 1,
        ]);
        Gate::before(fn ($user, $ability) => $ability === 'view_warehouse' ? true : null);
    }

    /** @test */
    public function staff_upload_replace_and_remove_a_photo()
    {
        // The admin layout needs a role the local database lacks: render the page in a bare layout.
        $dir = sys_get_temp_dir() . '/app-images-layout-' . uniqid();
        mkdir($dir . '/backend/layouts', 0777, true);
        file_put_contents($dir . '/backend/layouts/app.blade.php', "@yield('content')");
        $this->app['view']->getFinder()->prependLocation($dir);
        $html = app(AppImageController::class)->index()->with('errors', new ViewErrorBag())->render();
        $this->assertStringContainsString('Booking: &quot;Locker&quot; card', $html);
        $this->assertStringContainsString(asset('sk-assets/app/type-locker.jpg'), $html);

        $this->actingAs($this->admin)->post('/admin/app-images', [
            'slot' => 'floor:987654',
            'image' => UploadedFile::fake()->image('floor.jpg', 3200, 2000),
        ])->assertRedirect()->assertSessionHas('success');

        $first = AppImage::query()->where('slot', 'floor:987654')->firstOrFail();
        // Saved under storage/app/public, which /storage serves through the public/storage link.
        Storage::disk('local')->assertExists('public/' . $first->path);
        $this->assertSame(url('storage/' . $first->path), $first->url());
        $size = getimagesizefromstring(Storage::disk('local')->get('public/' . $first->path));
        $this->assertSame([1600, 1000], [$size[0], $size[1]]);

        // A new upload replaces the old file.
        $this->actingAs($this->admin)->post('/admin/app-images', [
            'slot' => 'floor:987654',
            'image' => UploadedFile::fake()->image('floor2.png', 400, 300),
        ])->assertRedirect();
        $second = AppImage::query()->where('slot', 'floor:987654')->firstOrFail();
        $this->assertStringEndsWith('.png', $second->path);
        Storage::disk('local')->assertMissing('public/' . $first->path);
        Storage::disk('local')->assertExists('public/' . $second->path);

        $this->actingAs($this->admin)->post('/admin/app-images/remove', ['slot' => 'floor:987654'])->assertRedirect();
        $this->assertNull(AppImage::query()->where('slot', 'floor:987654')->first());
        Storage::disk('local')->assertMissing('public/' . $second->path);
    }

    /** @test */
    public function unknown_places_and_non_images_are_refused()
    {
        $this->actingAs($this->admin)->post('/admin/app-images', [
            'slot' => '../../etc',
            'image' => UploadedFile::fake()->image('x.jpg', 100, 100),
        ])->assertRedirect()->assertSessionHas('error');

        $this->actingAs($this->admin)->post('/admin/app-images', [
            'slot' => 'type_unit',
            'image' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('image');

        $this->assertSame(0, AppImage::query()->whereIn('slot', ['../../etc', 'type_unit'])->count());
    }
}
