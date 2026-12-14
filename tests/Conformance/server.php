<?php

declare(strict_types=1);

use Escalated\Symfony\Tests\Kernel\EscalatedTestKernel;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$kernel = new EscalatedTestKernel('test', false, [
    'user_class' => TestUser::class, 'mcp' => ['enabled' => true], 'inbound_secret' => getenv('INBOUND_FIXTURE'),
]);
$request = Request::createFromGlobals();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
