<?php

namespace App\Http\Controllers\Auth;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Where a customer lands after signing in on the website.
 *
 * Laravel remembers the last protected page a visitor tried to open
 * (url.intended). The admin panel uses the same session, so that page can be
 * an admin URL; sending a customer there shows the admin login. Only a page
 * on this site outside /admin is followed, anything else goes to the
 * customer dashboard.
 */
trait RedirectsCustomerHome
{
    protected function redirectCustomerHome(Request $request): RedirectResponse
    {
        $home = url('/customer/dashboard');
        $intended = (string) $request->session()->pull('url.intended', '');
        if ($intended === '') {
            return redirect()->to($home);
        }

        $host = parse_url($intended, PHP_URL_HOST);
        $path = '/' . ltrim((string) parse_url($intended, PHP_URL_PATH), '/');
        $sameSite = $host === null || strcasecmp($host, $request->getHost()) === 0;
        $isAdmin = preg_match('#^/admin(/|$)#i', $path) === 1;

        return redirect()->to($sameSite && !$isAdmin ? $intended : $home);
    }
}
