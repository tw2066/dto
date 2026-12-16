<?php

declare(strict_types=1);

namespace HyperfTest\DTO\Aspect;

use Hyperf\Di\Aop\ProceedingJoinPoint;
use Hyperf\DTO\Aspect\ObjectNormalizerAspect;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
class ObjectNormalizerAspectTest extends TestCase
{
    public function testMapsDataToDto(): void
    {
        [$result, $delegated] = $this->processDenormalize(['name' => 'alice', 'age' => 30], ObjectNormalizerProbeDto::class);

        $this->assertFalse($delegated);
        $this->assertInstanceOf(ObjectNormalizerProbeDto::class, $result);
        $this->assertSame('alice', $result->name);
        $this->assertSame(30, $result->age);
    }

    public function testIgnoresUnknownKeys(): void
    {
        [$result, $delegated] = $this->processDenormalize(
            ['name' => 'alice', 'non_existent_key' => 'ignored'],
            ObjectNormalizerProbeDto::class
        );

        $this->assertFalse($delegated);
        $this->assertSame('alice', $result->name);
        $this->assertFalse(property_exists($result, 'non_existent_key'));
    }

    public function testMapsNestedDto(): void
    {
        [$result, $delegated] = $this->processDenormalize([
            'name' => 'alice',
            'address' => ['city' => 'Shanghai'],
        ], ObjectNormalizerProbeDto::class);

        $this->assertFalse($delegated);
        $this->assertInstanceOf(ObjectNormalizerProbeAddressDto::class, $result->address);
        $this->assertSame('Shanghai', $result->address->city);
    }

    public function testMapsDtoWithOptionalConstructorParameters(): void
    {
        [$result, $delegated] = $this->processDenormalize(['label' => 'ok'], ObjectNormalizerOptionalCtorDto::class);

        $this->assertFalse($delegated);
        $this->assertInstanceOf(ObjectNormalizerOptionalCtorDto::class, $result);
        $this->assertSame('ok', $result->label);
    }

    public function testDelegatesClassWithRequiredConstructorParametersToOriginalNormalizer(): void
    {
        $aspect = new ObjectNormalizerAspect();
        [$result, $delegated] = $this->processDenormalize(['amount' => 100], ObjectNormalizerRequiredCtorObject::class, $aspect);

        $this->assertTrue($delegated);
        $this->assertSame('delegated', $result);
    }

    public function testDelegatesEnumInterfaceAbstractAndArrayTypeToOriginalNormalizer(): void
    {
        $aspect = new ObjectNormalizerAspect();
        $types = [
            ObjectNormalizerProbeEnum::class,
            ObjectNormalizerProbeInterface::class,
            ObjectNormalizerAbstractDto::class,
            ObjectNormalizerProbeDto::class . '[]',
        ];

        foreach ($types as $type) {
            [$result, $delegated] = $this->processDenormalize(['name' => 'x'], $type, $aspect);
            $this->assertTrue($delegated, "Expected type [{$type}] to delegate to original normalizer");
            $this->assertSame('delegated', $result);
        }
    }

    public function testDelegatesScalarAndNullDataToOriginalNormalizer(): void
    {
        $aspect = new ObjectNormalizerAspect();
        foreach ([null, 'scalar', 123] as $data) {
            [$result, $delegated] = $this->processDenormalize($data, ObjectNormalizerProbeDto::class, $aspect);
            $this->assertTrue($delegated);
            $this->assertSame('delegated', $result);
        }
    }

    public function testDelegatesWhenDataIsAlreadyInstanceOfTargetTypeWithoutPollutingCache(): void
    {
        $aspect = new ObjectNormalizerAspect();
        $existing = new ObjectNormalizerProbeDto();
        $existing->name = 'keep-me';

        [$delegatedResult, $delegated] = $this->processDenormalize($existing, ObjectNormalizerProbeDto::class, $aspect);
        $this->assertTrue($delegated);
        $this->assertSame('delegated', $delegatedResult);

        // 同一类型后续传入数组数据仍应正常映射，不能被前一次 instanceof 回退污染缓存。
        [$mapped, $mappedDelegated] = $this->processDenormalize(['name' => 'bob', 'age' => 22], ObjectNormalizerProbeDto::class, $aspect);
        $this->assertFalse($mappedDelegated);
        $this->assertInstanceOf(ObjectNormalizerProbeDto::class, $mapped);
        $this->assertSame('bob', $mapped->name);
        $this->assertSame(22, $mapped->age);
    }

    /**
     * @return array{mixed, bool}
     */
    private function processDenormalize(mixed $data, string $type, ?ObjectNormalizerAspect $aspect = null): array
    {
        $delegated = false;
        $joinPoint = new ProceedingJoinPoint(
            fn () => null,
            'Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer',
            'denormalize',
            [
                'keys' => ['data' => $data, 'type' => $type],
                'order' => ['data', 'type'],
            ]
        );
        $joinPoint->pipe = static function () use (&$delegated) {
            $delegated = true;
            return 'delegated';
        };
        $result = ($aspect ?? new ObjectNormalizerAspect())->process($joinPoint);
        return [$result, $delegated];
    }
}

class ObjectNormalizerProbeDto
{
    public string $name = '';

    public int $age = 0;

    public ?ObjectNormalizerProbeAddressDto $address = null;
}

class ObjectNormalizerProbeAddressDto
{
    public string $city = '';
}

class ObjectNormalizerOptionalCtorDto
{
    public function __construct(public string $label = '')
    {
    }
}

class ObjectNormalizerRequiredCtorObject
{
    public function __construct(public int $amount)
    {
    }
}

enum ObjectNormalizerProbeEnum: string
{
    case ACTIVE = 'active';
}

interface ObjectNormalizerProbeInterface
{
}

abstract class ObjectNormalizerAbstractDto
{
    public string $name = '';
}
