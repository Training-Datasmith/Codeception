<?php

declare(strict_types=1);

namespace CodeceptionSystem\Tests;

use Codeception\Lib\Di;
use Codeception\Lib\ModuleContainer;
use Codeception\Module\Asserts;
use Codeception\Module\Db;
use Codeception\Module\Filesystem;
use Codeception\Module\PhpBrowser;
use Codeception\Module\WebDriver;
use Codeception\Stub;
use Codeception\Test\Cept;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use Symfony\Polyfill\Ctype\Ctype;
use Symfony\Polyfill\Mbstring\Mbstring;

final class ClusterPackagesTest extends TestCase
{
    private static ?int $appPort = null;

    /** @var resource|null */
    private static $phpServer = null;

  private static ?string $tempRoot = null;

    protected function setUp(): void
    {
        if (self::$appPort === null) {
            self::$appPort = self::freePort();
            $router = dirname(__DIR__, 2) . '/tests/data/app/index.php';
            $cmd = sprintf(
                '%s -S 127.0.0.1:%d %s 2>/dev/null',
                escapeshellarg(PHP_BINARY),
                self::$appPort,
                escapeshellarg($router)
            );
            self::$phpServer = self::startProcess($cmd);
            self::waitForPort(self::$appPort);
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::stopProcess(self::$phpServer);
        self::$phpServer = null;
        if (self::$tempRoot !== null && is_dir(self::$tempRoot)) {
            self::removeDir(self::$tempRoot);
        }
    }

    public function testAssertsModule(): void
    {
        $container = Stub::make(ModuleContainer::class);
        $module = new Asserts($container);
        $module->assertEquals(2, 2);
        $module->assertNotSame(1, 2);
        $this->assertStringContainsString(
            'module-asserts',
            (string) (new \ReflectionClass(Asserts::class))->getFileName()
        );
    }

    public function testFilesystemModule(): void
    {
        self::$tempRoot = sys_get_temp_dir() . '/codeception-system-fs-' . bin2hex(random_bytes(6));
        mkdir(self::$tempRoot, 0777, true);

        $container = Stub::make(ModuleContainer::class);
        $module = new Filesystem($container);
        $module->_before(Stub::makeEmpty(\Codeception\Test\Test::class));
        $module->amInPath(self::$tempRoot);
        $module->writeToFile('cluster.txt', 'cluster-package');
        $module->seeFileFound('cluster.txt');
        $module->seeInThisFile('cluster-package');
        $module->deleteFile('cluster.txt');
        $this->assertStringContainsString(
            'module-filesystem',
            (string) (new \ReflectionClass(Filesystem::class))->getFileName()
        );
    }

    public function testDbModuleSqlite(): void
    {
        $runtimeDir = __DIR__ . '/_runtime';
        if (!is_dir($runtimeDir)) {
            mkdir($runtimeDir, 0777, true);
        }
        $dbRel = 'tests/system/_runtime/cluster-db-' . bin2hex(random_bytes(8)) . '.db';
        $dbPath = dirname(__DIR__, 2) . '/' . $dbRel;
        if (is_file($dbPath)) {
            unlink($dbPath);
        }
        $pdo = new \PDO('sqlite:' . $dbPath);
        $pdo->exec('CREATE TABLE items (name TEXT)');
        unset($pdo);

        $container = new ModuleContainer(new Di(), []);
        $module = new Db($container, [
            'dsn' => 'sqlite:' . $dbRel,
            'user' => '',
            'password' => '',
            'cleanup' => false,
            'populate' => false,
        ]);
        $module->_initialize();
        $module->haveInDatabase('items', ['name' => 'indexed-row']);
        $module->seeInDatabase('items', ['name' => 'indexed-row']);
        $module->dontSeeInDatabase('items', ['name' => 'missing']);
        $this->assertStringContainsString(
            'module-db',
            (string) (new \ReflectionClass(Db::class))->getFileName()
        );
        if (is_file($dbPath)) {
            unlink($dbPath);
        }
    }

    public function testPhpBrowserAgainstDemoApp(): void
    {
        $container = Stub::make(ModuleContainer::class);
        $module = new PhpBrowser($container);
        $base = 'http://127.0.0.1:' . self::$appPort;
        $module->_setConfig(['url' => $base]);
        $module->_initialize();
        $module->_before(Stub::makeEmpty(Cept::class));
        $module->amOnPage('/info');
        $module->see('Information');
        $this->assertStringContainsString(
            'module-phpbrowser',
            (string) (new \ReflectionClass(PhpBrowser::class))->getFileName()
        );
    }

    public function testGuzzleAndPsrPackages(): void
    {
        $base = 'http://127.0.0.1:' . self::$appPort;
        $client = new Client(['base_uri' => $base]);
        $response = $client->sendRequest((new HttpFactory())->createRequest('GET', '/info'));
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('Information', (string) $response->getBody());

        $factory = new HttpFactory();
        $stream = $factory->createStream('body');
        $request = $factory->createRequest('GET', '/info')->withBody($stream);
        $this->assertInstanceOf(RequestInterface::class, $request);
        $this->assertInstanceOf(StreamInterface::class, $stream);
        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertInstanceOf(ClientInterface::class, $client);

        $this->assertStringContainsString(
            '/psr/http-client/',
            (string) (new \ReflectionClass(ClientInterface::class))->getFileName()
        );
        $this->assertStringContainsString(
            '/psr/http-message/',
            (string) (new \ReflectionClass(RequestInterface::class))->getFileName()
        );
        $this->assertStringContainsString(
            '/psr/http-factory/',
            (string) (new \ReflectionClass(\Psr\Http\Message\UriFactoryInterface::class))->getFileName()
        );
    }

    public function testSymfonyPolyfills(): void
    {
        $this->assertTrue(Ctype::ctype_digit('42'));
        $this->assertFalse(Ctype::ctype_digit('4a'));
        $this->assertSame(5, Mbstring::mb_strlen('héllo', 'UTF-8'));
        $this->assertStringContainsString(
            'polyfill-ctype',
            (string) (new \ReflectionClass(Ctype::class))->getFileName()
        );
        $this->assertStringContainsString(
            'polyfill-mbstring',
            (string) (new \ReflectionClass(Mbstring::class))->getFileName()
        );
    }

    public function testWebDriverHeadlessChrome(): void
    {
        if (!is_executable('/usr/bin/chromium') && !is_executable('/usr/bin/google-chrome')) {
            $this->fail('Chromium binary required for WebDriver cluster test');
        }
        $chrome = is_executable('/usr/bin/chromium') ? '/usr/bin/chromium' : '/usr/bin/google-chrome';
        $driverBin = self::resolveChromedriver();
        $driverPort = self::freePort();
        $cmd = sprintf(
            '%s --port=%d --allowed-ips=127.0.0.1 --allowed-origins=* --url-base=/wd/hub 2>/dev/null',
            escapeshellarg($driverBin),
            $driverPort
        );
        $chromedriver = self::startProcess($cmd);
        self::waitForPort($driverPort);

        try {
            $container = new ModuleContainer(new Di(), []);
            $module = new WebDriver($container, [
                'browser' => 'chrome',
                'url' => 'http://127.0.0.1:' . self::$appPort,
                'host' => '127.0.0.1',
                'port' => (string) $driverPort,
                'path' => '/wd/hub',
                'wait' => 0,
                'restart' => false,
                'capabilities' => [
                    'goog:chromeOptions' => [
                        'args' => ['--headless=new', '--disable-gpu', '--no-sandbox', '--disable-dev-shm-usage'],
                        'binary' => $chrome,
                    ],
                ],
            ]);
            $module->_initialize();
            $module->_initializeSession();
            $module->amOnPage('/info');
            $module->see('Information');
            $module->_closeSession();
            $this->assertStringContainsString(
                'module-webdriver',
                (string) (new \ReflectionClass(WebDriver::class))->getFileName()
            );
        } finally {
            self::stopProcess($chromedriver);
        }
    }

    private static function resolveChromedriver(): string
    {
        foreach (['/usr/bin/chromedriver', '/usr/local/bin/chromedriver'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }
        throw new \RuntimeException('chromedriver not found');
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException('Failed to bind free port: ' . $errstr);
        }
        $address = stream_socket_get_name($server, false);
        fclose($server);
        if (!is_string($address) || !str_contains($address, ':')) {
            throw new \RuntimeException('Could not resolve free port');
        }
        return (int) substr($address, strrpos($address, ':') + 1);
    }

    /**
     * @return resource
     */
    private static function startProcess(string $command)
    {
        $pipes = [];
        $proc = proc_open(
            $command,
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($proc)) {
            throw new \RuntimeException('Failed to start: ' . $command);
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        return $proc;
    }

    /**
     * @param resource|null $proc
     */
    private static function stopProcess($proc): void
    {
        if (is_resource($proc)) {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    private static function waitForPort(int $port, int $seconds = 30): void
    {
        $deadline = time() + $seconds;
        while (time() < $deadline) {
            $fp = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($fp)) {
                fclose($fp);
                return;
            }
            usleep(100_000);
        }
        throw new \RuntimeException("Port {$port} did not open in time");
    }

    private static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                self::removeDir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
