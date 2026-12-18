<?php

namespace App\Http\Middleware;

use Closure;

/**
 * Class RedirectIfAuthenticated.
 */
class RedirectIfAuthenticated
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @param  string|null  $guard
     * @return mixed
     */
    public function handle($request, Closure $next, $guard = null)
    {
        if (auth()->guard($guard)->check()) {
            // A signed-in customer belongs on the customer dashboard, not the
            // admin home (which shows the admin login to a customer).
            if ($guard === 'contact') {
                return redirect('/customer/dashboard');
            }

            $route = home_route();
            return redirect()->route(
                $route['route_name'],
                ['params' => $route['route_params']]
            );
        }

        return $next($request);
    }
}
