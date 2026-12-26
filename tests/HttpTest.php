<?php

declare(strict_types=1);

namespace Lockers\Tests;

use Lockers\Tests\Support\DatabaseTestCase;

/** The endpoint as a locker sees it: a real web server with the settings of a plain PHP, which prints errors. */
final class HttpTest extends DatabaseTestCase
{
    private const EVENT = '{"seq":1,"type":"parcel.placed","body":{"parcel":"P1","compartment":1,"recipient":"mia@example.org"}}';

    /** @var resource|null */
    private $server;
    private int $port;

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    public function testStoresRepeatsAndConflicts(): void
    {
        $this->serve();
        self::assertSame([202, 'stored'], $this->send(self::EVENT));
        self::assertSame([200, 'already stored'], $this->send(self::EVENT));
        self::assertSame(409, $this->send(str_replace('P1', 'P2', self::EVENT))[0]);
        self::assertSame(1, $this->value('SELECT COUNT(*) FROM inbox'));
    }

    public function testNothingIsStoredWithoutTheRightToken(): void
    {
        $this->serve();
        $refused = [401, 'unknown locker or wrong token'];
        self::assertSame($refused, $this->send(self::EVENT, token: 'token of B2'));
        self::assertSame($refused, $this->send(self::EVENT, token: ''));
        self::assertSame($refused, $this->send(self::EVENT, path: '/lockers/ZZ/events'), 'the same answer, so nobody can search for lockers');
        self::assertSame(0, $this->value('SELECT COUNT(*) FROM inbox'));
    }

    public function testMalformedRequestsAreRefusedForGood(): void
    {
        $this->serve();
        self::assertSame(400, $this->send('{"seq":1')[0]);
        self::assertSame(422, $this->send('{"seq":1,"type":"parcel.collected","body":{"parcel":"P1","weight":1e999}}')[0]);
        self::assertSame(413, $this->send(str_replace('mia', str_repeat('m', 70_000), self::EVENT))[0]);
        self::assertSame(404, $this->send(self::EVENT, path: '/lockers/A1/events/1')[0]);
    }

    /** The most expensive mistake would be a 2xx here: the locker would forget an event that nobody has. */
    public function testWithoutADatabaseTheLockerIsAskedToRepeat(): void
    {
        $this->serve(['DB_DSN' => 'mysql:host=127.0.0.1;port=1;dbname=nowhere']);
        self::assertSame([503, 'not stored, please send it again'], $this->send(self::EVENT));
    }

    public function testAMissingTableIsNoSuccessEither(): void
    {
        $this->serve();
        $this->db->pdo->exec('DROP TABLE inbox');
        self::assertSame([503, 'not stored, please send it again'], $this->send(self::EVENT));
    }

    /** @param array<string, string> $environment */
    private function serve(array $environment = []): void
    {
        $free = stream_socket_server('tcp://127.0.0.1:0') ?: self::fail('no free port');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($free, false), ':'), 1);
        fclose($free);
        // "env" and not the parameter env_vars, which leaves out empty values, for example an empty password.
        $variables = array_map(static fn (string $name, string $value): string => "$name=$value", array_keys($environment), $environment);
        $server = proc_open(
            ['env', ...$variables, PHP_BINARY, '-d', 'display_errors=1', '-S', "127.0.0.1:$this->port", __DIR__ . '/../public/index.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
        );
        $this->server = is_resource($server) ? $server : self::fail('the server did not start');
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $this->port) === false; ++$i) {
            usleep(20_000);
        }
    }

    /** @return array{int, string|null} status and message */
    private function send(string $body, string $token = 'token of A1', string $path = '/lockers/A1/events'): array
    {
        $request = curl_init("http://127.0.0.1:$this->port$path");
        self::assertNotFalse($request);
        curl_setopt_array($request, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => '', CURLOPT_TIMEOUT => 10,
            CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $token === '' ? [] : ["Authorization: Bearer $token"],
        ]);
        $answer = json_decode((string) curl_exec($request), true);

        return [curl_getinfo($request, CURLINFO_RESPONSE_CODE), is_array($answer) ? $answer['status'] ?? $answer['error'] : null];
    }
}
