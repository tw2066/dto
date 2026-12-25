<?php

declare(strict_types=1);

namespace HyperfTest\DTO\JsonMapper;

use ArrayObject;
use Closure;
use Hyperf\DTO\DtoCommon;
use Hyperf\DTO\Exception\MappingException;
use Hyperf\DTO\JsonMapper;
use Hyperf\DTO\Scan\PropertyEnum;
use Hyperf\DTO\Scan\PropertyManager;
use HyperfTest\DTO\JsonMapper\Fixtures\ResourceCompatDto;
use HyperfTest\DTO\Request\Address as ImportedAddress;
use PHPUnit\Framework\TestCase;
use stdClass;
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

    public function testSetterGenericParamDocblockAndUseAliasAreResolved(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'items' => [['city' => 'Chengdu']],
            'namedItems' => ['k1' => ['city' => 'Beijing']],
            'addresses' => [['name' => 'Shanghai']],
            'nullableItems' => null,
        ], new DocblockSetterGenericDto());

        $this->assertInstanceOf(DocblockTypeItem::class, $dto->getItems()[0]);
        $this->assertSame('Chengdu', $dto->getItems()[0]->city);

        $this->assertSame(['k1'], array_keys($dto->getNamedItems()));
        $this->assertInstanceOf(DocblockTypeItem::class, $dto->getNamedItems()['k1']);
        $this->assertSame('Beijing', $dto->getNamedItems()['k1']->city);

        $this->assertInstanceOf(ImportedAddress::class, $dto->getAddresses()[0]);
        $this->assertSame('Shanghai', $dto->getAddresses()[0]->name);

        $this->assertNull($dto->getNullableItems());

        // setter-only 泛型字段也能正常映射并被识别为嵌套类数组
        $dtoWithSetterOnly = $mapper->simpleMap([
            'extraItems' => [['city' => 'Shenzhen']],
        ], new DocblockSetterGenericDto());
        $this->assertInstanceOf(DocblockTypeItem::class, $dtoWithSetterOnly->extraBag[0]);
        $this->assertSame('Shenzhen', $dtoWithSetterOnly->extraBag[0]->city);
        $setterOnlyNested = $mapper->getSetterOnlyNestedProperties(DocblockSetterGenericDto::class);
        $this->assertArrayHasKey('extraItems', $setterOnlyNested);
        $this->assertSame(DocblockTypeItem::class, $setterOnlyNested['extraItems']->arrClassName);

        // 扫描器同样能从 setter 泛型 @param 提取 arrClassName
        $propertyManager = new PropertyManager(new DtoCommon(), new PropertyEnum());
        $itemsProp = $propertyManager->getProperty(DocblockSetterGenericDto::class, 'items');
        $namedProp = $propertyManager->getProperty(DocblockSetterGenericDto::class, 'namedItems');
        $addrProp = $propertyManager->getProperty(DocblockSetterGenericDto::class, 'addresses');
        $this->assertSame(DocblockTypeItem::class, $itemsProp->arrClassName);
        $this->assertSame(DocblockTypeItem::class, $namedProp->arrClassName);
        $this->assertSame(ImportedAddress::class, $addrProp->arrClassName);
    }

    public function testSetterParamDocblockMatchesFirstParameterName(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'items' => [['name' => 'PriorityTarget']],
        ], new DocblockSetterParamPriorityDto());

        // 多个 @param 标签并存时应按首个参数名匹配，而不是盲取第一个标签
        $this->assertInstanceOf(ImportedAddress::class, $dto->bag[0]);
        $this->assertSame('PriorityTarget', $dto->bag[0]->name);

        $setterOnlyNested = $mapper->getSetterOnlyNestedProperties(DocblockSetterParamPriorityDto::class);
        $this->assertSame(ImportedAddress::class, $setterOnlyNested['items']->arrClassName);
    }

    public function testNestedUntypedArrayAndObjectGenericsMapWithoutThrowing(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $obj = new stdClass();
        $obj->x = 1;
        $dto = $mapper->simpleMap([
            'rows' => ['r1' => ['a' => 1], 'r2' => (object) ['b' => 2]],
            'matrix' => [[['k' => 'v']]],
            'mixedRows' => [['id' => 1, 'meta' => ['ok' => true]]],
            'objects' => [$obj, ['y' => 2]],
        ], new DocblockNestedRawArrayDto());

        $this->assertSame(['r1' => ['a' => 1], 'r2' => ['b' => 2]], $dto->rows);
        $this->assertSame([[['k' => 'v']]], $dto->matrix);
        $this->assertSame([['id' => 1, 'meta' => ['ok' => true]]], $dto->mixedRows);
        $this->assertSame($obj, $dto->objects[0]);
        $this->assertInstanceOf(stdClass::class, $dto->objects[1]);
        $this->assertSame(2, $dto->objects[1]->y);
    }

    public function testNestedUntypedArrayRejectsScalarElement(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('is an array of type "array"');

        $mapper->simpleMap(['rows' => ['not-an-array']], new DocblockNestedRawArrayDto());
    }

    public function testNestedObjectArrayRejectsScalarElement(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $this->expectException(MappingException::class);
        $this->expectExceptionMessage('is an array of type "object"');

        $mapper->simpleMap(['objects' => ['not-an-object']], new DocblockNestedRawArrayDto());
    }

    public function testPhpstanPseudoTypesReduceToUnderlyingTypes(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'nonEmpty' => 123,
            'positive' => '42',
            'rangeInt' => '7',
            'numericStr' => 99,
            'className' => DocblockTypeItem::class,
            'flag' => '1',
            'tags' => [10, 20],
            'ids' => ['1', '2'],
            'classes' => [DocblockTypeItem::class],
            'scalarVal' => 'raw-scalar',
            'numericVal' => 3.14,
            'shapeObj' => (object) ['k' => 'v'],
        ], new DocblockPseudoTypesDto());

        $this->assertSame('123', $dto->nonEmpty);
        $this->assertSame(42, $dto->positive);
        $this->assertSame(7, $dto->rangeInt);
        $this->assertSame('99', $dto->numericStr);
        $this->assertSame(DocblockTypeItem::class, $dto->className);
        $this->assertTrue($dto->flag);
        $this->assertSame(['10', '20'], $dto->tags);
        $this->assertSame([1, 2], $dto->ids);
        $this->assertSame([DocblockTypeItem::class], $dto->classes);
        // scalar / numeric 归约到联合类型，安全回退原值写入
        $this->assertSame('raw-scalar', $dto->scalarVal);
        $this->assertSame(3.14, $dto->numericVal);
        $this->assertSame('v', $dto->shapeObj->k);
    }

    public function testAdditionalPseudoTypesRawShapesAndArrayKeyFallback(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $listShape = ['first', 1];
        $arrayKey = ['k' => 'v'];
        $dto = $mapper->simpleMap([
            'literalStr' => 123,
            'nonNegative' => '5',
            'falseFlag' => '0',
            'typedStrings' => [10, 20],
            'listShape' => $listShape,
            'arrayKey' => $arrayKey,
        ], new DocblockPseudoTypesDto());

        $this->assertSame('123', $dto->literalStr);
        $this->assertSame(5, $dto->nonNegative);
        $this->assertFalse($dto->falseFlag);
        $this->assertSame(['10', '20'], $dto->typedStrings);
        $this->assertSame($listShape, $dto->listShape);
        // array-key 底层为 string|int 联合类型，无法确定唯一目标，安全回退原值
        $this->assertSame($arrayKey, $dto->arrayKey);
    }

    public function testSelfStaticAndParentResolveToConcreteClasses(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'name' => 'root',
            'extra' => 'root-extra',
            'selfChild' => ['name' => 'self-child', 'extra' => 'ignored-on-base'],
            'thisNode' => ['name' => 'this-node', 'extra' => 'this-extra'],
            'selfList' => [['name' => 'self-1']],
            'children' => [
                ['name' => 'sub-1', 'extra' => 'e1', 'children' => [['name' => 'sub-1-1', 'extra' => 'e11']]],
            ],
            'parentNode' => ['name' => 'parent-node'],
        ], new DocblockSubTreeNode());

        // self 解析为声明类 DocblockBaseTreeNode，static/$this 解析为目标子类 DocblockSubTreeNode
        $this->assertSame(DocblockBaseTreeNode::class, get_class($dto->selfChild));
        $this->assertSame('self-child', $dto->selfChild->name);
        $this->assertInstanceOf(DocblockSubTreeNode::class, $dto->thisNode);
        $this->assertSame('this-extra', $dto->thisNode->extra);
        $this->assertInstanceOf(DocblockBaseTreeNode::class, $dto->selfList[0]);
        $this->assertSame('self-1', $dto->selfList[0]->name);

        $this->assertInstanceOf(DocblockSubTreeNode::class, $dto->children[0]);
        $this->assertSame('sub-1', $dto->children[0]->name);
        $this->assertSame('e1', $dto->children[0]->extra);
        $this->assertInstanceOf(DocblockSubTreeNode::class, $dto->children[0]->children[0]);
        $this->assertSame('e11', $dto->children[0]->children[0]->extra);

        $this->assertSame(DocblockBaseTreeNode::class, get_class($dto->parentNode));
        $this->assertSame('parent-node', $dto->parentNode->name);

        // 扫描器对递归 self/static 结构同样不会死循环，并能正确识别 arrClassName
        $propertyManager = new PropertyManager(new DtoCommon(), new PropertyEnum());
        $childrenProp = $propertyManager->getProperty(DocblockSubTreeNode::class, 'children');
        $selfProp = $propertyManager->getProperty(DocblockSubTreeNode::class, 'selfChild');
        $thisProp = $propertyManager->getProperty(DocblockSubTreeNode::class, 'thisNode');
        $selfListProp = $propertyManager->getProperty(DocblockSubTreeNode::class, 'selfList');
        $parentProp = $propertyManager->getProperty(DocblockSubTreeNode::class, 'parentNode');
        $this->assertSame(DocblockSubTreeNode::class, $childrenProp->arrClassName);
        $this->assertSame(DocblockBaseTreeNode::class, $selfProp->className);
        $this->assertSame(DocblockSubTreeNode::class, $thisProp->className);
        $this->assertSame(DocblockBaseTreeNode::class, $selfListProp->arrClassName);
        $this->assertSame(DocblockBaseTreeNode::class, $parentProp->className);
    }

    public function testNativeSelfPropertyResolvesToDeclaringClass(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'name' => 'root',
            'next' => ['name' => 'second'],
        ], new DocblockNativeSelfNode());

        $this->assertInstanceOf(DocblockNativeSelfNode::class, $dto->next);
        $this->assertSame('second', $dto->next->name);
    }

    public function testNativeParentPropertyResolvesToParentClass(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'name' => 'child',
            'parentNode' => ['name' => 'base'],
        ], new DocblockNativeParentChild());

        $this->assertInstanceOf(DocblockNativeParentBase::class, $dto->parentNode);
        $this->assertSame('base', $dto->parentNode->name);

        $propertyManager = new PropertyManager(new DtoCommon(), new PropertyEnum());
        $parentProp = $propertyManager->getProperty(DocblockNativeParentChild::class, 'parentNode');
        $this->assertSame(DocblockNativeParentBase::class, $parentProp->className);
    }

    public function testResourceResolvesToSameNamespaceClass(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap(['item' => ['x' => '7']], new ResourceCompatDto());

        // 非全局命名空间存在同名 resource 类时保留兼容解析，而不是当作内置资源回退
        $this->assertInstanceOf(\HyperfTest\DTO\JsonMapper\Fixtures\resource::class, $dto->item);
        $this->assertSame(7, $dto->item->x);
    }

    public function testNonMappableBuiltinDocblockTypesFallBackSafely(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $fn = static fn (): string => 'ok';
        $dto = $mapper->simpleMap([
            'handler' => $fn,
            'callback' => $fn,
            'stringCallback' => $fn,
            'closure' => $fn,
            'handle' => 'raw-handle',
            'voidLike' => 'raw-void',
            'neverLike' => 'raw-never',
            'intersected' => 'raw-intersection',
        ], new DocblockNonMappableTypesDto());

        $this->assertSame($fn, $dto->handler);
        $this->assertSame($fn, $dto->callback);
        $this->assertSame($fn, $dto->stringCallback);
        $this->assertSame($fn, $dto->closure);
        $this->assertSame('raw-handle', $dto->handle);
        $this->assertSame('raw-void', $dto->voidLike);
        $this->assertSame('raw-never', $dto->neverLike);
        $this->assertSame('raw-intersection', $dto->intersected);
        // 无父类的类上写 @var parent 时安全回退原值
        $dtoParent = $mapper->simpleMap(['noParent' => 'raw-parent'], new DocblockNonMappableTypesDto());
        $this->assertSame('raw-parent', $dtoParent->noParent);
    }

    public function testKeyLookupOffsetAccessFallsBackWhileContainerOffsetAccessStillWorks(): void
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'keyLookup' => 'city-name',
            'indexLookup' => 123,
            'arrayKeyLookup' => 'raw',
            'nonContainerAccess' => 'raw-non-container',
            'containerArray' => [1, 2],
            'containerObject' => [['city' => 'Chengdu']],
        ], new DocblockOffsetAccessDto());

        $this->assertSame('city-name', $dto->keyLookup);
        $this->assertSame(123, $dto->indexLookup);
        $this->assertSame('raw', $dto->arrayKeyLookup);
        $this->assertSame('raw-non-container', $dto->nonContainerAccess);
        $this->assertSame(['1', '2'], $dto->containerArray);
        $this->assertInstanceOf(ArrayObject::class, $dto->containerObject);
        $this->assertInstanceOf(DocblockTypeItem::class, $dto->containerObject[0]);
        $this->assertSame('Chengdu', $dto->containerObject[0]->city);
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

class DocblockSetterGenericDto
{
    public array $extraBag = [];

    /** @var array<DocblockTypeItem> */
    private array $items = [];

    private array $namedItems = [];

    private array $addresses = [];

    private ?array $nullableItems = [];

    /**
     * @param array<DocblockTypeItem> $items
     */
    public function setItems(array $items): void
    {
        $this->items = $items;
    }

    /**
     * @param array<string, DocblockTypeItem> $namedItems
     */
    public function setNamedItems(array $namedItems): void
    {
        $this->namedItems = $namedItems;
    }

    /**
     * @param list<ImportedAddress> $addresses
     */
    public function setAddresses(array $addresses): void
    {
        $this->addresses = $addresses;
    }

    /**
     * @param array<DocblockTypeItem> $nullableItems
     */
    public function setNullableItems(?array $nullableItems): void
    {
        $this->nullableItems = $nullableItems;
    }

    public function getItems(): array
    {
        return $this->items;
    }

    public function getNamedItems(): array
    {
        return $this->namedItems;
    }

    public function getAddresses(): array
    {
        return $this->addresses;
    }

    public function getNullableItems(): ?array
    {
        return $this->nullableItems;
    }

    /**
     * @param array<DocblockTypeItem> $extraItems
     */
    public function setExtraItems(array $extraItems): void
    {
        $this->extraBag = $extraItems;
    }
}

class DocblockSetterParamPriorityDto
{
    public array $bag = [];

    /**
     * @param array<DocblockTypeItem> $other
     * @param array<ImportedAddress> $items
     */
    public function setItems(array $items): void
    {
        $this->bag = $items;
    }
}

class DocblockNestedRawArrayDto
{
    /** @var array<array> */
    public array $rows = [];

    /** @var list<array<array>> */
    public array $matrix = [];

    /** @var array<int, array<string, mixed>> */
    public array $mixedRows = [];

    /** @var array<object> */
    public array $objects = [];
}

class DocblockPseudoTypesDto
{
    /** @var non-empty-string */
    public string $nonEmpty = '';

    /** @var positive-int */
    public int $positive = 0;

    /** @var int<0, 100> */
    public int $rangeInt = 0;

    /** @var numeric-string */
    public string $numericStr = '';

    /** @var class-string<DocblockTypeItem> */
    public string $className = '';

    /** @var true */
    public bool $flag = false;

    /** @var literal-string */
    public string $literalStr = '';

    /** @var non-negative-int */
    public int $nonNegative = 0;

    /** @var false */
    public bool $falseFlag = true;

    /** @var array<non-empty-string> */
    public array $typedStrings = [];

    /** @var list{int, string} */
    public array $listShape = [];

    /** @var array-key */
    public $arrayKey;

    /** @var list<non-empty-string> */
    public array $tags = [];

    /** @var array<positive-int> */
    public array $ids = [];

    /** @var array<class-string<DocblockTypeItem>> */
    public array $classes = [];

    /** @var scalar */
    public $scalarVal;

    /** @var numeric */
    public $numericVal;

    /** @var object{k: string} */
    public object $shapeObj;
}

class DocblockBaseTreeNode
{
    public string $name = '';

    /** @var null|self */
    public $selfChild;

    /** @var $this */
    public $thisNode;

    /** @var self[] */
    public array $selfList = [];

    /** @var list<static> */
    public array $children = [];
}

class DocblockSubTreeNode extends DocblockBaseTreeNode
{
    public string $extra = '';

    /** @var null|parent */
    public $parentNode;
}

class DocblockNativeSelfNode
{
    public string $name = '';

    public ?self $next = null;
}

class DocblockNativeParentBase
{
    public string $name = '';
}

class DocblockNativeParentChild extends DocblockNativeParentBase
{
    public ?parent $parentNode = null;
}

class DocblockNonMappableTypesDto
{
    /** @var callable */
    public $handler;

    /** @var callable(int): void */
    public $callback;

    /** @var callable(int): string */
    public $stringCallback;

    /** @var Closure(): string */
    public $closure;

    /** @var resource */
    public $handle;

    /** @var void */
    public $voidLike;

    /** @var never */
    public $neverLike;

    /** @var DocblockTypeItem&stdClass */
    public $intersected;

    /** @var parent */
    public $noParent;
}

class DocblockOffsetAccessDto
{
    /** @var DocblockTypeItem['city'] */
    public string $keyLookup = '';

    /** @var DocblockTypeItem[0] */
    public int $indexLookup = 0;

    /** @var array['id'] */
    public $arrayKeyLookup;

    /** @var DocblockTypeItem[DocblockTypeItem] */
    public $nonContainerAccess;

    /** @var array[string] */
    public array $containerArray = [];

    /** @var \ArrayObject[DocblockTypeItem] */
    public $containerObject;
}
