<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\RouteCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ZatcaDashboardRoutingTest extends TestCase
{
    public static function dashboardRequests(): array
    {
        return [
            'standalone' => ['http://salepro.test/zatca-ksa'],
            'trailing slash' => ['http://salepro.test/zatca-ksa/'],
            'tenant host' => ['http://mainul.saleprosaas.test/zatca-ksa'],
        ];
    }

    #[DataProvider('dashboardRequests')]
    public function test_dashboard_matches_zatca_instead_of_public_ecommerce(string $url): void
    {
        $route = $this->app['router']->getRoutes()->match(Request::create($url));

        self::assertSame('zatca.ksa.dashboard', $route->getName());
        self::assertStringEndsWith('ZatcaController@index', $route->getActionName());
        self::assertContains('auth', $route->gatherMiddleware());
        self::assertContains('module.access:zatcaintegrationksa', $route->gatherMiddleware());
        self::assertNotContains('ecommerce', $route->gatherMiddleware());
    }

    public function test_ordinary_cms_pages_and_zatca_related_content_slugs_still_match_ecommerce(): void
    {
        foreach (['about-test-company', 'zatca-ksa-help'] as $slug) {
            $route = $this->app['router']->getRoutes()->match(Request::create('http://salepro.test/'.$slug));
            self::assertSame('{slug}', $route->uri());
            self::assertSame('Modules\\Ecommerce\\Http\\Controllers\\FrontController@page', $route->getActionName());
        }
    }

    #[DataProvider('dashboardRequests')]
    public function test_cached_routes_keep_dashboard_and_login_protection(string $url): void
    {
        $routes = new RouteCollection;
        foreach ($this->app['router']->getRoutes() as $route) {
            if (in_array($route->uri(), ['zatca-ksa', '{slug}'], true)) {
                $routes->add(clone $route);
            }
        }
        $cache = $routes->compile();
        $compiled = (new CompiledRouteCollection($cache['compiled'], $cache['attributes']))
            ->setRouter($this->app['router'])->setContainer($this->app);
        $matched = $compiled->match(Request::create($url));

        self::assertSame('zatca.ksa.dashboard', $matched->getName());
        self::assertContains('auth', $matched->gatherMiddleware());
        self::assertContains('module.access:zatcaintegrationksa', $matched->gatherMiddleware());
        self::assertNotContains('ecommerce', $matched->gatherMiddleware());
    }

    public function test_missing_zatca_routes_preserve_original_ecommerce_routing(): void
    {
        // Model an absent/disabled module without changing the installed files.
        $routes = new RouteCollection;
        foreach ($this->app['router']->getRoutes() as $route) {
            if (!str_starts_with((string) $route->getName(), 'zatca.ksa.')) {
                $routes->add($route);
            }
        }

        // With no ZATCA module, its URL has the same public-page behaviour as
        // any other slug. No reservation or change to Ecommerce is installed.
        $route = $routes->match(Request::create('http://salepro.test/zatca-ksa'));
        self::assertSame('{slug}', $route->uri());
        self::assertSame('Modules\\Ecommerce\\Http\\Controllers\\FrontController@page', $route->getActionName());
    }
}
