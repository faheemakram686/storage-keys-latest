<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A photo the customer app shows. `slot` says where: one of SCREENS, or
 * "warehouse:{id}" / "floor:{id}". `path` is relative to storage/app/public,
 * which public/storage links to, so the photo is served at /storage/{path}.
 */
class AppImage extends Model
{
    protected $fillable = ['slot', 'path'];

    /**
     * Fixed places in the app, with the label staff see and the image used
     * until one is uploaded (from the app design, in public/sk-assets/app).
     */
    public const SCREENS = [
        'login_background' => ['label' => 'Sign in / sign up header background', 'default' => 'login-gradient.jpg'],
        'home_banner' => ['label' => 'Home: "Need more space?" card', 'default' => 'home-banner.jpg'],
        'type_unit' => ['label' => 'Booking: "Storage Unit" card', 'default' => 'type-unit.jpg'],
        'type_locker' => ['label' => 'Booking: "Locker" card', 'default' => 'type-locker.jpg'],
    ];

    public static function warehouseSlot(int $id): string
    {
        return 'warehouse:' . $id;
    }

    public static function floorSlot(int $id): string
    {
        return 'floor:' . $id;
    }

    public static function isValidSlot(string $slot): bool
    {
        return array_key_exists($slot, self::SCREENS)
            || (bool) preg_match('/^(warehouse|floor):[1-9][0-9]{0,9}$/', $slot);
    }

    public function url(): string
    {
        return url('storage/' . $this->path);
    }

    /**
     * Where a path is kept on the "local" disk (storage/app). The "public"
     * disk is not used: in this project its root is storage/app too, so files
     * there would miss the public/storage link. Blog and product images are
     * saved under public/ for the same reason.
     */
    public static function diskPath(string $path): string
    {
        return 'public/' . ltrim($path, '/');
    }

    /**
     * Full URLs for these slots, keyed by slot. Slots with no upload are left
     * out, except fixed screens, which fall back to their default image.
     *
     * @param  string[]  $slots
     * @return array<string, string>
     */
    public static function urls(array $slots): array
    {
        $urls = static::query()->whereIn('slot', $slots ?: [''])->get()
            ->mapWithKeys(fn (self $image) => [$image->slot => $image->url()])
            ->all();

        foreach ($slots as $slot) {
            if (!isset($urls[$slot]) && isset(self::SCREENS[$slot])) {
                $urls[$slot] = asset('sk-assets/app/' . self::SCREENS[$slot]['default']);
            }
        }

        return $urls;
    }
}
