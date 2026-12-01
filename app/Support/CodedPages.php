<?php

namespace App\Support;

use App\Models\Page;

/**
 * The coded (Blade) content pages a CMS page may take over, besides the location pages
 * (App\Support\LocationPages). Shop, cart, checkout, booking, blog and account pages are
 * application screens and are never replaced.
 *
 * A DB page takes over one of these only when it is published AND was made as a takeover
 * (pages.replaces_coded). Older DB copies with the same slug stay hidden, so opening a page
 * here can never put stale content on the live site.
 */
class CodedPages
{
    /** Slug of the DB page that stands in for "/". */
    public const HOME = 'home';

    /** @return array<string, string> slug => view */
    public static function views(): array
    {
        $views = [self::HOME => 'ui.pages.landing'];
        foreach ([
            'storage-options',
            'personal-storage',
            'business-storage',
            'warehouse-storage',
            'furniture-storage',
            'box-storage',
            'appliance-storage',
            'residential-storage',
            'climate-controlled-storage',
            'moving-services',
            'luggage-storage',
            'car-storage',
            'short-term-storage',
            'vehicle-storage',
            'long-term-storage',
            'office-storage',
            'art-storage',
            'equipment-storage',
            'construction-storage',
            'boat-storage',
            'pharmaceutical-storage',
            'about-us',
            'contact-us',
            'frequently-asked-questions',
            'privacy-policy',
            'security-policy',
            'support-policy',
            'cookie-policy',
            'terms-of-service',
        ] as $slug) {
            $views[$slug] = 'ui.pages.' . $slug;
        }

        return $views;
    }

    /** @return list<string> */
    public static function slugs(): array
    {
        return array_keys(self::views());
    }

    public static function has(string $slug): bool
    {
        return isset(self::views()[$slug]);
    }

    /** "/" and "" mean the homepage; other values lose their surrounding slashes. */
    public static function normalize(string $slugOrPath): string
    {
        $slug = trim(trim($slugOrPath), '/');

        return $slug === '' ? self::HOME : $slug;
    }

    /** The public path of a DB page slug. */
    public static function path(string $slug): string
    {
        return $slug === self::HOME ? '/' : '/' . $slug;
    }

    /** Whether this DB page, once published, is what visitors see instead of a coded page. */
    public static function takesOver(Page $page): bool
    {
        $slug = (string) $page->slug;
        if (LocationPages::isCmsEditable($slug)) {
            return true;
        }

        return self::has($slug) && (bool) $page->getAttribute('replaces_coded');
    }

    /** A DB copy of a coded page that never goes live (made before the page was opened to the CMS). */
    public static function isStaleCopy(Page $page): bool
    {
        return self::has((string) $page->slug) && !self::takesOver($page);
    }

    /** The published DB page shown instead of the coded page, if any. */
    public static function livePage(string $slug): ?Page
    {
        if (!self::has($slug) && !LocationPages::isCmsEditable($slug)) {
            return null;
        }
        $page = Page::query()->published()->where('slug', $slug)->first();

        return $page && self::takesOver($page) ? $page : null;
    }
}
