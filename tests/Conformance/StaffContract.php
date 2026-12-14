<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Conformance;

use Escalated\Symfony\Entity\CannedResponse;
use Escalated\Symfony\Entity\Department;
use Escalated\Symfony\Entity\Macro;
use Escalated\Symfony\Tests\Kernel\Mcp\McpTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class StaffContract extends McpTestCase
{
    private const URI = 'https://aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.chromiumapp.org/';
    private const PAGE = '/support/agent/connect-extension';

    public function testSharedHttpContracts(): void
    {
        $suite = realpath((string) getenv('ESCALATED_CONFORMANCE_DIR'));
        self::assertNotFalse($suite);
        self::assertFileExists($suite.'/node_modules/vitest/vitest.mjs');
        $db = tempnam(sys_get_temp_dir(), 'staff');
        $url = 'sqlite:///'.str_replace('\\', '/', $db);
        $_SERVER['ESCALATED_TEST_DATABASE_URL'] = $url;
        $inbound = bin2hex(random_bytes(32));
        $server = null;
        try {
            $this->boot(['inbound_secret' => $inbound]);
            $admin = $this->agent('admin@example.com', ['ROLE_ESCALATED_ADMIN']);
            $this->agent('other@example.com');
            $em = static::entityManager();
            $department = (new Department())->setName('Support')->setSlug('support')->setIsActive(true);
            $em->persist($department);
            $em->persist((new Macro())->setName('Raise priority')->setActions([['type' => 'priority', 'value' => 'high']])->setIsShared(true));
            $em->persist((new CannedResponse())->setTitle('Greeting')->setBody('Hello!')->setIsShared(true));
            $em->flush();
            for ($i = 1; $i <= 4; ++$i) {
                $this->ticket(['reference' => 'TKT-100'.$i, 'department' => $department, 'guest_name' => 'Customer', 'guest_email' => 'customer@example.test', 'assigned_to' => 1 === $i ? $this->agent->getId() : null]);
            }
            $this->client->loginUser($this->agent);
            $code = $this->approve();
            $second = $this->approve();
            $this->client->loginUser($admin);
            $cookies = [];
            foreach ($this->client->getCookieJar()->all() as $cookie) {
                $cookies[] = $cookie->getName().'='.$cookie->getValue();
            }
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket);
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            $server = new Process([PHP_BINARY, '-S', $address, __DIR__.'/server.php'], null, ['ESCALATED_TEST_DATABASE_URL' => $url, 'INBOUND_FIXTURE' => $inbound]);
            $server->disableOutput();
            $server->start();
            for ($i = 0; $i < 100; ++$i) {
                $socket = @stream_socket_client('tcp://'.$address);
                if ($socket) {
                    fclose($socket);
                    break;
                }
                usleep(50000);
            }
            self::assertTrue($server->isRunning());
            $issue = fn () => $this->tokens()->createToken((int) $this->agent->getId(), 'Conformance', ['agent'])['plainTextToken'];
            $fixtures = [
                'URL' => 'http://'.$address.'/support/api/v1', 'TOKEN' => $issue(), 'REVOCABLE_TOKEN' => $issue(),
                'ADMIN_TOKEN' => $this->tokens()->createToken((int) $admin->getId(), 'Admin', ['admin', 'agent'])['plainTextToken'],
                'MCP_TOKEN' => $this->token, 'POSTMARK_TOKEN' => $inbound, 'POSTMARK_AUTH' => 'inbound-secret', 'POSTMARK_PATH' => '/support/escalated/webhook/email/inbound?adapter=postmark',
                'WEB_SESSION' => implode('; ', $cookies), 'WEB_PREFIX' => '/support', 'PAGES' => dirname(__DIR__).'/Fixtures/escalated-pages.json',
                'CONNECT_CODE' => $code, 'CONNECT_CODE_2' => $second, 'CONNECT_REDIRECT_URI' => self::URI,
                'CONNECT_VERIFIER' => 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', 'FORBIDDEN_TRANSITION' => 'open:live',
            ];
            $failed = [];
            foreach (['staff', 'mail', 'mcp', 'ui'] as $name) {
                if ('mail' === $name) {
                    $fixtures['TOKEN'] = $issue();
                }
                $env = [];
                foreach ($fixtures as $key => $value) {
                    if (getenv('GITHUB_ACTIONS')) {
                        echo '::add-mask::'.$value."\n";
                    }
                    $env['ESCALATED_CONFORMANCE_'.$key] = $value;
                }
                $args = ['node', 'node_modules/vitest/vitest.mjs', 'run'];
                if ('staff' !== $name) {
                    array_push($args, '--config', 'vitest.'.$name.'.config.ts');
                }
                $proc = new Process($args, $suite, $env);
                if (0 !== $proc->run(static function ($type, $buffer) {echo $buffer; })) {
                    $failed[] = $name;
                }
            }
            self::assertSame([], $failed);
        } finally {
            $server?->stop();
            self::ensureKernelShutdown();
            (new Filesystem())->remove($db);
            unset($_SERVER['ESCALATED_TEST_DATABASE_URL']);
        }
    }

    private function approve(): string
    {
        $data = ['redirect_uri' => self::URI, 'state' => 'request', 'code_challenge_method' => 'S256', 'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', 'client_name' => 'Conformance'];
        $this->client->request('GET', self::PAGE.'?'.http_build_query($data), server: ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'text/html']);
        self::assertResponseIsSuccessful();
        $csrf = $this->client->getCookieJar()->get('XSRF-TOKEN')?->getValue();
        $this->client->jsonRequest('POST', self::PAGE.'/approve', $data, ['HTTP_X_XSRF_TOKEN' => $csrf, 'HTTP_X_INERTIA' => 'true']);
        self::assertResponseStatusCodeSame(409);
        $location = $this->client->getResponse()->headers->get('X-Inertia-Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $params);

        return $params['code'];
    }
}
