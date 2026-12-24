<?php

declare(strict_types=1);

namespace HyperfTest\DTO\JsonMapper;

use BadMethodCallException;
use Error;
use Hyperf\DTO\Annotation\ArrayType;
use Hyperf\DTO\Annotation\JSONField;
use Hyperf\DTO\Exception\DtoException;
use Hyperf\DTO\Exception\MappingException;
use Hyperf\DTO\JsonMapper;
use PHPUnit\Framework\TestCase;
use TypeError;
use ValueError;

/**
 * @internal
 * @coversNothing
 */
class JsonMapperCompatibilityTest extends TestCase
{
    public function testUpstreamMapEntryIsDisabled(): void
    {
        $this->expectException(BadMethodCallException::class);
        $this->expectExceptionMessage('use simpleMap()');
        $this->mapper()->map(['id' => 7], new CompatibilityAcronymDto());
    }

    public function testAcronymSetterOnlyAcceptsPrimaryKey(): void
    {
        $mapper = $this->mapper();
        $this->assertSame(7, $mapper->simpleMap(['id' => 7], new CompatibilityAcronymDto())->getId());
        $this->assertSame(0, $mapper->simpleMap(['ID' => 8], new CompatibilityAcronymDto())->getId());
        $this->assertSame(0, $mapper->simpleMap(['Id' => 9], new CompatibilityAcronymDto())->getId());
    }

    public function testOnlyPrimaryHeaderKeyIsAccepted(): void
    {
        // 无别名时属性名即 primaryKey：连字符/大小写变体被忽略是 4.0 精确匹配的预期行为。
        // 需要映射真实 Header 键（x-request-id）时，用 #[JSONField('x-request-id')] 显式声明别名。
        $mapper = $this->mapper();
        $dto = $mapper->simpleMap(['xRequestId' => 'accepted'], new CompatibilityHeaderDto());
        $this->assertSame('accepted', $dto->xRequestId);

        foreach (['XRequestId', 'x-request-id', 'X-Request-Id'] as $key) {
            $dto = $mapper->simpleMap([$key => 'ignored'], new CompatibilityHeaderDto());
            $this->assertSame('', $dto->xRequestId);
        }
    }

    public function testInvalidUnionValuesThrowMappingExceptionInsteadOfTypeError(): void
    {
        $dto = $this->mapper()->simpleMap(['value' => 5], new CompatibilityUnionPropertyDto());
        // null|int|string 的反射首成员是 string
        $this->assertSame('5', $dto->value);

        foreach ([new CompatibilityUnionPropertyDto(), new CompatibilityUnionSetterDto()] as $dto) {
            try {
                $this->mapper()->simpleMap(['value' => ['x']], $dto);
                $this->fail('Expected MappingException was not thrown.');
            } catch (MappingException $e) {
                $this->assertInstanceOf(DtoException::class, $e);
                $this->assertStringContainsString('cannot be converted to string', $e->getMessage());
            }
        }
    }

    /**
     * 非枚举类的构造参数类型错误保持原生 TypeError：
     * createInstance() 只把枚举、接口和抽象类的实例化错误转为库异常。
     */
    public function testNonEnumConstructorTypeErrorIsNotWrapped(): void
    {
        $mapper = $this->mapper();
        $mapper->bStrictObjectTypeChecking = false;

        try {
            $mapper->simpleMap(['value' => 'abc'], new CompatibilityCtorTypeErrorDto());
            $this->fail('Expected TypeError was not thrown.');
        } catch (TypeError $exception) {
            $this->assertStringContainsString('must be of type int', $exception->getMessage());
        }
    }

    /**
     * 非抽象类构造器内部抛出的 Error 同样原样上抛，避免被误判成“无法实例化抽象类”。
     */
    public function testNonAbstractConstructorErrorIsNotWrapped(): void
    {
        $mapper = $this->mapper();
        $mapper->bStrictObjectTypeChecking = false;

        $this->expectException(Error::class);
        $this->expectExceptionMessage('constructor failure');

        $mapper->simpleMap(['value' => 'boom'], new CompatibilityCtorErrorDto());
    }

    public function testNullArrayElementsUseLibraryExceptionAtVariadicBoundary(): void
    {
        $mapper = $this->mapper();
        $mapper->bStrictNullTypesInArrays = false;

        try {
            $mapper->simpleMap(['children' => [['name' => 'a'], null]], new CompatibilityVariadicParentDto());
            $this->fail('Expected MappingException was not thrown.');
        } catch (MappingException $e) {
            $this->assertInstanceOf(TypeError::class, $e->getPrevious());
        }

        $result = $mapper->mapArray([['name' => 'a'], null], [], CompatibilityVariadicChildDto::class);
        $this->assertInstanceOf(CompatibilityVariadicChildDto::class, $result[0]);
        $this->assertNull($result[1]);
    }

    public function testVariadicSetterAcceptsSingleScalar(): void
    {
        $dto = $this->mapper()->simpleMap(['ids' => 5], new CompatibilityIntegerVariadicDto());

        $this->assertSame([5], $dto->ids);
    }

    public function testNullInputMapsToDefaultObject(): void
    {
        $dto = $this->mapper()->simpleMap(null, new CompatibilityHeaderDto());

        $this->assertSame('', $dto->xRequestId);
    }

    public function testInvalidBackedEnumValuesUseLibraryException(): void
    {
        foreach ([['status' => 'bad'], ['statuses' => ['bad']]] as $input) {
            try {
                $this->mapper()->simpleMap($input, new CompatibilityEnumDto());
                $this->fail('Expected MappingException was not thrown.');
            } catch (MappingException $e) {
                $this->assertInstanceOf(ValueError::class, $e->getPrevious());
            }
        }
    }

    public function testInvalidIntBackedEnumTypeUsesLibraryException(): void
    {
        try {
            $this->mapper()->simpleMap(['status' => 'abc'], new CompatibilityIntEnumDto());
            $this->fail('Expected MappingException was not thrown.');
        } catch (MappingException $e) {
            $this->assertInstanceOf(TypeError::class, $e->getPrevious());
        }
    }

    public function testInterfaceAndAbstractTargetsUseLibraryException(): void
    {
        foreach ([new CompatibilityInterfaceDto(), new CompatibilityAbstractDto()] as $dto) {
            try {
                $this->mapper()->simpleMap(['value' => []], $dto);
                $this->fail('Expected MappingException was not thrown.');
            } catch (MappingException $e) {
                $this->assertStringContainsString('concrete class', $e->getMessage());
            }
        }
    }

    public function testMapArrayClassMapAcceptsBothLeadingSlashKeyForms(): void
    {
        $cases = [
            ['\\' . CompatibilityShape::class, CompatibilityShape::class],
            [CompatibilityShape::class, '\\' . CompatibilityShape::class],
        ];
        foreach ($cases as [$registeredKey, $inputType]) {
            $mapper = $this->mapper();
            $mapper->classMap[$registeredKey] = CompatibilityCircle::class;

            $result = $mapper->mapArray([['name' => 'ok']], [], $inputType);

            $this->assertInstanceOf(CompatibilityCircle::class, $result[0]);
            $this->assertSame('ok', $result[0]->name);
        }
    }

    public function testMapArrayClassFactoriesAcceptBothLeadingSlashKeyForms(): void
    {
        $cases = [
            ['\\' . CompatibilityShape::class, CompatibilityShape::class],
            [CompatibilityShape::class, '\\' . CompatibilityShape::class],
        ];
        foreach ($cases as [$registeredKey, $inputType]) {
            $mapper = $this->mapper();
            $mapper->classFactories[$registeredKey] = static fn () => new CompatibilityCircle();

            $result = $mapper->mapArray([['name' => 'ok']], [], $inputType);

            $this->assertInstanceOf(CompatibilityCircle::class, $result[0]);
            $this->assertSame('ok', $result[0]->name);
        }
    }

    public function testIterablePropertiesAndSettersAcceptArrayInput(): void
    {
        $propertyDto = $this->mapper()->simpleMap(['items' => [1, 2]], new CompatibilityIterablePropertyDto());
        $setterDto = $this->mapper()->simpleMap(['items' => [1, 2]], new CompatibilityIterableSetterDto());

        $this->assertSame([1, 2], $propertyDto->items);
        $this->assertSame([1, 2], $setterDto->getItems());
    }

    public function testUnsupportedBuiltinTypeThrowsLibraryException(): void
    {
        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('built-in type');
        $this->mapper()->simpleMap(['callback' => ['strlen']], new CompatibilityCallableSetterDto());
    }

    public function testUnsupportedUnionSetterKeepsReflectionNullability(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap(['value' => null], new CompatibilityNullableUnionSetterDto());

        $this->assertNull($dto->getValue());
    }

    public function testArrayTypeErrorMentionsJsonAliasAndDtoProperty(): void
    {
        try {
            $this->mapper()->simpleMap(['city_new' => 123], new CompatibilityAliasArrayDto());
            $this->fail('Expected MappingException was not thrown.');
        } catch (MappingException $e) {
            $this->assertStringContainsString('JSON property "city_new"', $e->getMessage());
            $this->assertStringContainsString('CompatibilityAliasArrayDto::$cityArr', $e->getMessage());
            $this->assertStringContainsString(
                'must be an array of HyperfTest\DTO\JsonMapper\CompatibilityAliasArrayItemDto',
                $e->getMessage()
            );
            $this->assertStringContainsString('integer given', $e->getMessage());
        }
    }

    private function mapper(): JsonMapper
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;
        $mapper->bStrictNullTypes = false;
        return $mapper;
    }
}

class CompatibilityAcronymDto
{
    private int $id = 0;

    public function setID(int $id): void
    {
        $this->id = $id;
    }

    public function getId(): int
    {
        return $this->id;
    }
}

class CompatibilityHeaderDto
{
    public string $xRequestId = '';
}

class CompatibilityUnionPropertyDto
{
    public null|int|string $value = null;
}

class CompatibilityUnionSetterDto
{
    private int|string $value = 0;

    public function setValue(int|string $value): void
    {
        $this->value = $value;
    }
}

class CompatibilityNullableUnionSetterDto
{
    private null|int|string $value = null;

    /** @param null|int|string $value */
    public function setValue($value): void
    {
        $this->value = $value;
    }

    public function getValue(): null|int|string
    {
        return $this->value;
    }
}

class CompatibilityCtorTypeErrorValue
{
    public function __construct(public int $n)
    {
    }
}

class CompatibilityCtorTypeErrorDto
{
    public ?CompatibilityCtorTypeErrorValue $value = null;
}

class CompatibilityCtorErrorValue
{
    public function __construct()
    {
        throw new Error('constructor failure');
    }
}

class CompatibilityCtorErrorDto
{
    public ?CompatibilityCtorErrorValue $value = null;
}

class CompatibilityVariadicChildDto
{
    public string $name = '';
}

class CompatibilityVariadicParentDto
{
    public array $children = [];

    public function setChildren(CompatibilityVariadicChildDto ...$children): void
    {
        $this->children = $children;
    }
}

class CompatibilityIntegerVariadicDto
{
    public array $ids = [];

    public function setIds(int ...$ids): void
    {
        $this->ids = $ids;
    }
}

enum CompatibilityStatusEnum: string
{
    case ACTIVE = 'active';
}

class CompatibilityEnumDto
{
    public CompatibilityStatusEnum $status;

    /** @var CompatibilityStatusEnum[] */
    public array $statuses = [];
}

enum CompatibilityIntStatusEnum: int
{
    case ON = 1;
}

class CompatibilityIntEnumDto
{
    public CompatibilityIntStatusEnum $status;
}

interface CompatibilityShape
{
}

class CompatibilityInterfaceDto
{
    public CompatibilityShape $value;
}

abstract class CompatibilityAbstractValue
{
}

class CompatibilityAbstractDto
{
    public CompatibilityAbstractValue $value;
}

class CompatibilityCircle implements CompatibilityShape
{
    public string $name = '';
}

class CompatibilityIterablePropertyDto
{
    public iterable $items = [];
}

class CompatibilityIterableSetterDto
{
    private iterable $items = [];

    public function setItems(iterable $items): void
    {
        $this->items = $items;
    }

    public function getItems(): iterable
    {
        return $this->items;
    }
}

class CompatibilityCallableSetterDto
{
    private $callback;

    public function setCallback(callable $callback): void
    {
        $this->callback = $callback;
    }

    public function getCallback(): callable
    {
        return $this->callback;
    }
}

class CompatibilityAliasArrayDto
{
    #[ArrayType(CompatibilityAliasArrayItemDto::class)]
    #[JSONField('city_new')]
    public array $cityArr = [];
}

class CompatibilityAliasArrayItemDto
{
    public string $name = '';
}
