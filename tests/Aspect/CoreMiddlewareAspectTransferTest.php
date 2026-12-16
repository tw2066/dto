<?php

declare(strict_types=1);

namespace HyperfTest\DTO\Aspect;

use Hyperf\Context\Context;
use Hyperf\Contract\Arrayable;
use Hyperf\Contract\Jsonable;
use Hyperf\Di\Aop\ProceedingJoinPoint;
use Hyperf\DTO\Aspect\CoreMiddlewareAspect;
use Hyperf\DTO\Scan\MethodParametersManager;
use Hyperf\HttpMessage\Server\Response;
use Hyperf\HttpServer\CoreMiddleware;
use HyperfTest\DTO\AbstractTestCase;
use JsonSerializable;
use Mockery as m;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;

/**
 * CoreMiddlewareAspect::transferToResponse 拦截边界测试：
 * 仅普通对象由 Aspect 编码为 JSON，其余类型全部委托回原 CoreMiddleware 管道。
 *
 * @internal
 * @coversNothing
 */
class CoreMiddlewareAspectTransferTest extends AbstractTestCase
{
    public function testObjectResponseReturnsJsonWithoutCallingOriginalPipeline(): void
    {
        $object = new stdClass();
        $object->name = 'dto';

        [$result, $delegated] = $this->processTransfer($object);

        $this->assertFalse($delegated);
        $this->assertSame('application/json', $result->getHeaderLine('content-type'));
        $this->assertSame('{"name":"dto"}', (string) $result->getBody());
    }

    public function testJsonSerializableObjectReturnsJsonWithoutCallingOriginalPipeline(): void
    {
        $object = new class implements JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['user_name' => 'alice'];
            }
        };

        [$result, $delegated] = $this->processTransfer($object);

        $this->assertFalse($delegated);
        $this->assertSame('application/json', $result->getHeaderLine('content-type'));
        $this->assertSame('{"user_name":"alice"}', (string) $result->getBody());
    }

    public function testStringResponseDelegatesToOriginalPipeline(): void
    {
        [$result, $delegated] = $this->processTransfer('hello');

        $this->assertTrue($delegated);
        $this->assertSame('delegated:string', $result);
    }

    public function testResponseInterfaceDelegatesToOriginalPipeline(): void
    {
        [$result, $delegated] = $this->processTransfer(new Response());

        $this->assertTrue($delegated);
        $this->assertSame('delegated:object', $result);
    }

    public function testArrayResponseDelegatesToOriginalPipeline(): void
    {
        [$result, $delegated] = $this->processTransfer(['name' => 'dto']);

        $this->assertTrue($delegated);
        $this->assertSame('delegated:array', $result);
    }

    public function testArrayableResponseDelegatesToOriginalPipeline(): void
    {
        $arrayable = m::mock(Arrayable::class);

        [$result, $delegated] = $this->processTransfer($arrayable);

        $this->assertTrue($delegated);
        $this->assertSame('delegated:object', $result);
    }

    public function testJsonableResponseDelegatesToOriginalPipeline(): void
    {
        $jsonable = m::mock(Jsonable::class);

        [$result, $delegated] = $this->processTransfer($jsonable);

        $this->assertTrue($delegated);
        $this->assertSame('delegated:object', $result);
    }

    public function testScalarAndNullResponsesDelegateToOriginalPipeline(): void
    {
        [$intResult, $intDelegated] = $this->processTransfer(123);
        [$nullResult, $nullDelegated] = $this->processTransfer(null);

        $this->assertTrue($intDelegated);
        $this->assertSame('delegated:integer', $intResult);
        $this->assertTrue($nullDelegated);
        $this->assertSame('delegated:NULL', $nullResult);
    }

    public function testProcessRoutesOtherMethodsToOriginalPipeline(): void
    {
        $aspect = $this->makeAspect();
        $pjp = new ProceedingJoinPoint(
            fn () => null,
            CoreMiddleware::class,
            'otherMethod',
            ['keys' => []]
        );
        $pjp->pipe = fn ($p) => 'original_result';

        $this->assertSame('original_result', $aspect->process($pjp));
    }

    private function makeAspect(): CoreMiddlewareAspect
    {
        return new CoreMiddlewareAspect(
            m::mock(ContainerInterface::class),
            m::mock(MethodParametersManager::class)
        );
    }

    /**
     * @return array{mixed, bool}
     */
    private function processTransfer(mixed $response): array
    {
        Context::set(ResponseInterface::class, new Response());
        $delegated = false;
        $pjp = new ProceedingJoinPoint(
            fn () => null,
            CoreMiddleware::class,
            'transferToResponse',
            ['keys' => ['response' => $response, 'request' => m::mock(ServerRequestInterface::class)]]
        );
        $pjp->pipe = static function (ProceedingJoinPoint $point) use (&$delegated) {
            $delegated = true;
            return 'delegated:' . gettype($point->arguments['keys']['response']);
        };

        $result = $this->makeAspect()->process($pjp);
        return [$result, $delegated];
    }
}
