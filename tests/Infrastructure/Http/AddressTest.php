<?php

declare(strict_types=1);

namespace FortyFives\Tests\Infrastructure\Http;

use FortyFives\Infrastructure\Http\Routes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/** The same code answers at 45s.wkapp.com (base '') and wkapp.com/45/ (base '/45'). */
final class AddressTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function bases(): array
    {
        return ['45s.wkapp.com' => [''], 'wkapp.com/45' => ['/45']];
    }

    #[DataProvider('bases')]
    public function testHomeGoesToTheLobbyAtTheSameAddress(string $base): void
    {
        $response = $this->get($base, '/', 'text/html');
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($base . '/lobby.html', $response->getHeaderLine('Location'));
    }

    #[DataProvider('bases')]
    public function testHealth(string $base): void
    {
        $this->assertSame(200, $this->get($base, '/health')->getStatusCode());
        $home = json_decode((string) $this->get($base, '/')->getBody(), true);
        $this->assertSame($base . '/health', $home['health']);
    }

    public function testPagesNameNoFixedAddress(): void
    {
        $public = dirname(__DIR__, 3) . '/public';
        foreach ([...glob("$public/*.html"), "$public/player-modal.js", "$public/js/sequencer.js"] as $file) {
            $this->assertDoesNotMatchRegularExpression('#[\'"`]/45[/\'"`]#', (string) file_get_contents($file), basename($file));
        }
    }

    private function get(string $base, string $path, string $accept = 'application/json'): \Psr\Http\Message\ResponseInterface
    {
        $app = AppFactory::create();
        $app->setBasePath($base);
        $app->addRoutingMiddleware();
        Routes::register($app, ['base_path' => $base]);
        return $app->handle((new ServerRequestFactory())->createServerRequest('GET', $base . $path)->withHeader('Accept', $accept));
    }
}
