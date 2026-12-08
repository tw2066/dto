<?php

declare(strict_types=1);

namespace HyperfTest\DTO\JsonMapper;

use ArrayObject;
use Hyperf\DTO\DtoCommon;
use Hyperf\DTO\JsonMapper;
use Hyperf\DTO\Scan\PropertyEnum;
use Hyperf\DTO\Scan\PropertyManager;
use PHPUnit\Framework\TestCase;
use UnitEnum;

/**
 * @internal
 * @coversNothing
 */
class JsonMapperDocblockTypeTest extends TestCase
{
    public function testNullableAndGenericClassArraysAreMappedAndScanned(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;
        $mapper->bStrictNullTypes = false;
        $dto = $mapper->simpleMap([
            'x' => [['city' => 'A']],
            'y' => [['city' => 'B']],
            'z' => [['city' => 'C']],
            'w' => [['city' => 'D']],
        ], new DocblockTypeHolder());

        foreach (['x' => 'A', 'y' => 'B', 'z' => 'C', 'w' => 'D'] as $field => $city) {
            $this->assertInstanceOf(DocblockTypeItem::class, $dto->{$field}[0]);
            $this->assertSame($city, $dto->{$field}[0]->city);
        }

        $propertyManager = new PropertyManager(new DtoCommon(), new PropertyEnum());
        foreach (['x', 'y', 'z', 'w'] as $field) {
            $property = $propertyManager->getProperty(DocblockTypeHolder::class, $field);
            $this->assertSame(DocblockTypeItem::class, $property->arrClassName);
            $this->assertTrue($property->isClassArray());
        }
    }

    public function testGenericClassArrayKeepsStringKeys(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;
        $mapper->bStrictNullTypes = false;

        $dto = $mapper->simpleMap([
            'w' => ['k1' => ['city' => 'A'], 'abc' => ['city' => 'B']],
        ], new DocblockTypeHolder());

        // 键保留是映射契约：元素转换成对象，但字符串键原样写回，不做重排
        $this->assertSame(['k1', 'abc'], array_keys($dto->w));
        $this->assertInstanceOf(DocblockTypeItem::class, $dto->w['k1']);
        $this->assertSame('A', $dto->w['k1']->city);
        $this->assertSame('B', $dto->w['abc']->city);
    }

    public function testUnsupportedUnionDocblockFallsBackToDeclaredArrayType(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap(['items' => [['city' => 'A']]], new DocblockUnsupportedUnionDto());

        // 不支持的联合类型被忽略，回退到反射类型 array，子项按原值保留
        $this->assertSame([['city' => 'A']], $dto->items);
    }

    public function testUnsupportedUnionDocblockDoesNotBreakUnrelatedFields(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap(['name' => 'alice'], new DocblockUnionHolderDto());
        $this->assertSame('alice', $dto->name);

        // 第一次调用不再抛错，后续映射仍保持完整元数据
        $dto = $mapper->simpleMap(['name' => 'bob'], new DocblockUnionHolderDto());
        $this->assertSame('bob', $dto->name);
    }

    public function testUnsupportedUnionDocblockFallsBackToRawValue(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap(['value' => 'hello'], new DocblockUnionHolderDto());

        // 联合类型无法确定映射目标，按原值写入
        $this->assertSame('hello', $dto->value);
    }

    public function testMixedGenericArrayDocblockNormalizesToArray(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap(['items' => [1, 2]], new DocblockMixedGenericArrayDto());

        // array<mixed> 归一为 array，值原样保留
        $this->assertSame([1, 2], $dto->items);
    }

    public function testNullableElementArrayDocblockFallsBackToRawValue(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $input = [['city' => 'A'], null];
        $dto = $mapper->simpleMap(['items' => $input], new DocblockNullableElementArrayDto());

        // 可空元素数组无法确定元素类型，整体按原值写入
        $this->assertSame($input, $dto->items);
    }

    public function testNonArrayGenericDocblockFallsBackToRawValue(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $input = [['city' => 'A']];
        $dto = $mapper->simpleMap(['items' => $input], new DocblockNonArrayGenericDto());

        // 非数组泛型（如 ArrayObject<T>）不参与映射，保留原值
        $this->assertSame($input, $dto->items);
    }

    public function testGenericUnionDocblockFallsBackToRawValue(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $input = [['city' => 'A']];
        $dto = $mapper->simpleMap(['items' => $input], new DocblockGenericUnionDto());

        // 泛型联合类型归一失败后整体按原值写入
        $this->assertSame($input, $dto->items);
    }

    public function testNullableShorthandInsideCompoundFallsBackToRawValue(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap(['items' => ['raw']], new DocblockCompoundNullableDto());

        // 联合类型中出现可空简写时无法确定唯一类型，保留原值
        $this->assertSame(['raw'], $dto->items);
    }

    public function testThirdPartyUnionDocblockClassCanBeMappedByKnownKeys(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $server = $mapper->simpleMap(['url' => 'http://localhost'], new DocblockThirdPartyServer());
        $this->assertSame('http://localhost', $server->url);

        // 启动扫描同样不应抛错，且字段元数据完整
        $propertyManager = new PropertyManager(new DtoCommon(), new PropertyEnum());
        $properties = $propertyManager->getPropertyByClass(DocblockThirdPartyServer::class);
        $this->assertArrayHasKey('url', $properties);
        $this->assertArrayHasKey('enum', $properties);
    }
}

class DocblockMixedGenericArrayDto
{
    /** @var array<mixed> */
    public array $items = [];
}

class DocblockNullableElementArrayDto
{
    /** @var array<?DocblockTypeItem> */
    public $items;
}

class DocblockNonArrayGenericDto
{
    /** @var ArrayObject<DocblockTypeItem> */
    public $items;
}

class DocblockGenericUnionDto
{
    /** @var null|ArrayObject<DocblockTypeItem> */
    public $items;
}

class DocblockCompoundNullableDto
{
    /** @var (?DocblockTypeItem)|string */
    public $items;
}

class DocblockTypeItem
{
    public string $city = '';
}

class DocblockTypeHolder
{
    /** @var null|DocblockTypeItem[] */
    public array $x = [];

    /** @var list<DocblockTypeItem> */
    public array $y = [];

    /** @var array<DocblockTypeItem> */
    public array $z = [];

    /** @var array<string, DocblockTypeItem> */
    public array $w = [];
}

class DocblockUnsupportedUnionDto
{
    /** @var DocblockTypeItem[]|int[] */
    public array $items = [];
}

class DocblockUnionHolderDto
{
    public string $name = '';

    public null|int|string $value = null;
}

class DocblockThirdPartyBase
{
    /** @var class-string|list<bool|float|int|string|UnitEnum> */
    public array $enum = [];
}

class DocblockThirdPartyServer extends DocblockThirdPartyBase
{
    public string $url = '';
}
