<?php

use Nip\Router\Loader\DelegatingLoader;
use Nip\Router\Generator\UrlGenerator;
use Nip\Router\Console\CacheCommand;
use Nip\Router\Console\ClearCommand;
use Nip\Router\Route\Route as NipRoute;
use Nip\Router\RouteCollection;
use Nip\Router\Router;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection as SymfonyRouteCollection;

class SymfonyCompatibilityTest extends TestCase
{
    public function testConsoleCommandsCanBeConfigured(): void
    {
        $cache = new CacheCommand();
        $clear = new ClearCommand();

        self::assertSame('router:cache', $cache->getName());
        self::assertSame('Create a route cache file for faster route registration', $cache->getDescription());
        self::assertSame('router:clear', $clear->getName());
        self::assertSame('Remove the route cache', $clear->getDescription());
    }

    public function testConsoleCommandsCanClearAndCreateRouteCache(): void
    {
        $cacheDir = tempnam(sys_get_temp_dir(), 'router-console-');
        self::assertNotFalse($cacheDir);
        $app = new class($cacheDir) {
            private $cacheDir;

            public function __construct(string $cacheDir)
            {
                $this->cacheDir = $cacheDir;
            }

            public function getCachedRoutesPath(): string
            {
                return $this->cacheDir;
            }
        };
        $router = new Router(new ClosureLoader(), function () {
            $routes = new SymfonyRouteCollection();
            $routes->add('article', new Route('/articles/{id}'));

            return $routes;
        });
        $clear = $this->getMockBuilder(ClearCommand::class)->onlyMethods(['getByticApp'])->getMock();
        $clear->method('getByticApp')->willReturn($app);
        $cache = $this->getMockBuilder(CacheCommand::class)->onlyMethods(['getByticApp', 'getFromContainer'])->getMock();
        $cache->method('getByticApp')->willReturn($app);
        $cache->method('getFromContainer')->with('router')->willReturn($router);

        try {
            $console = new Application();
            if (method_exists($console, 'addCommand')) {
                $console->addCommand($clear);
                $console->addCommand($cache);
            } else {
                $console->add($clear);
                $console->add($cache);
            }

            $tester = new CommandTester($cache);
            self::assertSame(0, $tester->execute([]));
            self::assertStringContainsString('Routes  cached cleared!', $tester->getDisplay());
            self::assertStringContainsString('Routes  cached successfully!', $tester->getDisplay());
            self::assertDirectoryExists($cacheDir);

            $tester = new CommandTester($clear);
            self::assertSame(0, $tester->execute([]));
            self::assertFileDoesNotExist($cacheDir);
        } finally {
            (new Filesystem())->remove($cacheDir);
        }
    }

    public function testSymfonyRoutesCanBeLoadedMatchedAndGenerated(): void
    {
        $resolver = new LoaderResolver([new ClosureLoader()]);
        $loader = new DelegatingLoader($resolver);
        $resource = function () {
            $routes = new SymfonyRouteCollection();
            $routes->add('article', new Route('/articles/{id}', ['id' => '1']));

            return $routes;
        };
        $router = new Router($loader, $resource);

        self::assertInstanceOf(RouteCollection::class, $router->getRouteCollection());
        self::assertTrue($router->getRouteCollection()->has('article'));
        self::assertTrue(isset($router->getRouteCollection()['article']));
        self::assertTrue($router->hasRoute('article'));
        self::assertTrue((new UrlGenerator($router->getRouteCollection(), new RequestContext()))->hasRoute('article'));
        self::assertSame('/articles/42', $router->generate('article', ['id' => '42']));
        self::assertSame('/articles/42', $router->assemble('article', ['id' => '42']));
        self::assertEquals(
            ['id' => '42', '_route' => 'article'],
            $router->matchRequest(Request::create('/articles/42'))
        );
    }

    public function testRouterAcceptsSymfonyLoadersDirectly(): void
    {
        $resource = function () {
            $routes = new SymfonyRouteCollection();
            $routes->add('article', new Route('/articles/{id}'));

            return $routes;
        };
        $router = new Router(new ClosureLoader(), $resource);

        $routes = $router->getRouteCollection();
        self::assertInstanceOf(RouteCollection::class, $routes);
        self::assertSame($routes, $router->getRouteCollection());
        self::assertTrue($routes->has('article'));
        self::assertSame('/articles/42', $router->generate('article', ['id' => '42']));
        self::assertEquals(
            ['id' => '42', '_route' => 'article'],
            $router->matchRequest(Request::create('/articles/42'))
        );
    }

    public function testLegacyRoutesCanBeUsedAlongsideSymfonyRoutes(): void
    {
        $router = new Router();
        $router->initRouteCollection();
        $legacy = new NipRoute();
        $legacy->setName('legacy');
        $legacy->setPath('/legacy');
        $router->addRoute($legacy);
        $router->getRouteCollection()->add('article', new Route('/articles/{id}'));

        self::assertTrue($router->getRouteCollection()->has($legacy));
        self::assertTrue($router->getRouteCollection()->has('article'));
        self::assertSame('/legacy', $router->assemble('legacy'));
        self::assertSame('/articles/42', $router->generate('article', ['id' => '42']));
        self::assertEquals(['_route' => 'legacy'], $router->matchRequest(Request::create('/legacy')));
    }

    public function testCachedSymfonyRoutesCanBeReused(): void
    {
        $cacheDir = tempnam(sys_get_temp_dir(), 'router-compatibility-');
        self::assertNotFalse($cacheDir);
        unlink($cacheDir);

        $resource = function () {
            $routes = new SymfonyRouteCollection();
            $routes->add('article', new Route('/articles/{id}'));

            return $routes;
        };

        try {
            for ($i = 0; $i < 2; ++$i) {
                $router = new Router(new ClosureLoader(), $resource, ['cache_dir' => $cacheDir]);
                self::assertTrue($router->hasRoute('article'));
                self::assertSame('/articles/42', $router->generate('article', ['id' => '42']));
                self::assertEquals(
                    ['id' => '42', '_route' => 'article'],
                    $router->matchRequest(Request::create('/articles/42'))
                );
            }
        } finally {
            (new Filesystem())->remove($cacheDir);
        }
    }
}
