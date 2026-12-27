<?php
namespace App\Tests;

use PHPUnit\Framework\TestCase;

class DeploymentTest extends TestCase
{
    private $directory;
    private $server;
    private $port;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/ommacomics-deploy-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/public', 0777, true);
        mkdir($this->directory . '/var', 0777, true);
        copy(__DIR__ . '/../public/githook.php', $this->directory . '/public/githook.php');
        copy(__DIR__ . '/../deploy.sh', $this->directory . '/deploy.sh');
    }

    protected function tearDown(): void
    {
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    public function testWebhookRequestsDeploymentOnlyForAuthenticatedMasterUpdates()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertNotFalse($socket, $error);
        $address = stream_socket_get_name($socket, false);
        $this->port = (int) substr(strrchr($address, ':'), 1);
        fclose($socket);

        $environment = getenv();
        $environment['GITHUB_WEBHOOK_SECRET'] = 'test-secret';
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $this->directory . '/public'],
            [['pipe', 'r'], ['file', '/dev/null', 'a'], ['file', '/dev/null', 'a']],
            $pipes,
            $this->directory,
            $environment
        );
        $this->assertIsResource($this->server);
        fclose($pipes[0]);
        for ($i = 0; $i < 100; ++$i) {
            $connection = @stream_socket_client('tcp://127.0.0.1:' . $this->port);
            if ($connection) {
                fclose($connection);
                break;
            }
            usleep(10000);
        }
        $this->assertLessThan(100, $i, 'PHP server did not start');

        $push = json_encode(['ref' => 'refs/heads/master', 'deleted' => false]);
        $merged = json_encode(['action' => 'closed', 'pull_request' => [
            'merged' => true, 'base' => ['ref' => 'master'],
        ]]);
        $cases = [
            ['push', $push, 'application/json', true, 200, true, "Deployment requested.\n"],
            ['push', 'payload=' . urlencode($push), 'application/x-www-form-urlencoded', true, 200, true],
            ['pull_request', $merged, 'application/json', true, 200, true],
            ['push', json_encode(['ref' => 'refs/heads/other']), 'application/json', true, 200, false, "Ignored: push must update refs/heads/master without deleting it.\n"],
            ['push', json_encode(['ref' => 'refs/heads/master', 'deleted' => true]), 'application/json', true, 200, false],
            ['pull_request', json_encode(['action' => 'closed', 'pull_request' => ['merged' => false, 'base' => ['ref' => 'master']]]), 'application/json', true, 200, false, "Ignored: pull request must be closed and merged into master.\n"],
            ['pull_request', json_encode(['action' => 'closed', 'pull_request' => ['merged' => true, 'base' => ['ref' => 'other']]]), 'application/json', true, 200, false],
            ['pull_request', json_encode(['action' => 'opened', 'pull_request' => ['merged' => true, 'base' => ['ref' => 'master']]]), 'application/json', true, 200, false],
            ['', json_encode(['event' => 'push', 'ref' => 'refs/heads/master']), 'application/json', true, 200, false, "Ignored: unsupported or missing X-GitHub-Event header.\n"],
            ['ping', $push, 'application/json', true, 200, false, "Ignored: unsupported or missing X-GitHub-Event header.\n"],
            ['push', '{', 'application/json', true, 400, false],
            ['push', $push, 'application/json', false, 401, false],
        ];
        foreach ($cases as $case) {
            [$event, $body, $type, $validSignature, $status, $requested] = $case;
            $signature = hash_hmac('sha256', $body, $validSignature ? 'test-secret' : 'wrong-secret');
            $context = stream_context_create(['http' => [
                'method' => 'POST',
                'header' => "Content-Type: $type\r\nX-GitHub-Event: $event\r\nX-Hub-Signature-256: sha256=$signature\r\n",
                'content' => $body,
                'ignore_errors' => true,
            ]]);
            $response = file_get_contents('http://127.0.0.1:' . $this->port . '/githook.php', false, $context);
            $this->assertStringContainsString(' ' . $status . ' ', $http_response_header[0]);
            if (isset($case[6])) {
                $this->assertSame($case[6], $response);
            }
            $request = $this->directory . '/var/deploy.request';
            $this->assertSame($requested, is_file($request), $body);
            if (is_file($request)) {
                unlink($request);
            }
        }
    }

    public function testFailedDeploymentIsNotRepeatedAndNewRequestsArePreserved()
    {
        mkdir($this->directory . '/stubs');
        mkdir($this->directory . '/bin');
        $stub = <<<'SH'
#!/bin/sh
echo "$(basename "$0") $*" >> "$TEST_CALLS"
if [ "$(basename "$0")" = git ]; then
    [ "${TEST_NEW_REQUEST:-0}" = 0 ] || touch "$TEST_DIR/var/deploy.request"
    [ "${TEST_FAIL:-0}" = 0 ] || exit 1
fi
SH;
        foreach (['git', 'composer', 'npm'] as $command) {
            file_put_contents($this->directory . '/stubs/' . $command, $stub);
            chmod($this->directory . '/stubs/' . $command, 0755);
        }
        file_put_contents($this->directory . '/bin/console', '<?php file_put_contents(getenv("TEST_CALLS"), "migrate\n", FILE_APPEND);');
        $calls = $this->directory . '/calls';
        $environment = getenv();
        $environment['PATH'] = $this->directory . '/stubs:' . $environment['PATH'];
        $environment['TEST_DIR'] = $this->directory;
        $environment['TEST_CALLS'] = $calls;
        touch($this->directory . '/var/deploy.request');
        $environment['TEST_FAIL'] = '1';
        $this->assertSame(1, $this->runDeployment($environment));
        clearstatcache();
        $this->assertFalse(is_file($this->directory . '/var/deploy.request'));
        $this->assertSame(0, $this->runDeployment($environment));
        $this->assertSame("git pull\n", file_get_contents($calls));

        touch($this->directory . '/var/deploy.request');
        $environment['TEST_FAIL'] = '0';
        $environment['TEST_NEW_REQUEST'] = '1';
        $this->assertSame(0, $this->runDeployment($environment));
        clearstatcache();
        $this->assertTrue(is_file($this->directory . '/var/deploy.request'));
        $this->assertStringContainsString("migrate\nnpm ci\nnpm run build\n", file_get_contents($calls));
    }

    private function runDeployment(array $environment)
    {
        $process = proc_open(
            ['sh', '-eu', $this->directory . '/deploy.sh'],
            [['pipe', 'r'], ['file', '/dev/null', 'a'], ['file', '/dev/null', 'a']],
            $pipes,
            sys_get_temp_dir(),
            $environment
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        return proc_close($process);
    }
}
