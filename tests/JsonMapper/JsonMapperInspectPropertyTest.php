<?php

declare(strict_types=1);

namespace HyperfTest\DTO\JsonMapper;

use Hyperf\DTO\Annotation\ArrayType;
use Hyperf\DTO\Annotation\JSONField;
use Hyperf\DTO\JsonMapper;
use HyperfTest\DTO\AbstractTestCase;
use HyperfTest\DTO\Request\Address;
use ReflectionClass;
use ReflectionMethod;

/**
 * JsonMapper::inspectProperty 类型推断分支测试
 *
 * 优先级: setter 类型声明 > setter @param > 属性(继承链/大小写兜底)
 * > ArrayType 注解 > @var(联合截断) > 构造器 @param > PHP 原生类型
 *
 * @internal
 * @coversNothing
 */
class JsonMapperInspectPropertyTest extends AbstractTestCase
{
    public function testJsonFieldAliasMapsToPublicPropertyWithoutGeneratedSetter(): void
    {
        $mapper = $this->makeMapper();

        $result = $mapper->simpleMap(['user_name' => 'alias-value'], new InspectPublicAliasDto());

        $this->assertSame('alias-value', $result->name);
    }

    public function testLegacyPrivateAliasSetterIsNotUsed(): void
    {
        $mapper = $this->makeMapper();
        $dto = new InspectAliasDto();

        $result = $mapper->simpleMap(['user_name' => 'alias-value'], $dto);

        $this->assertSame('', $result->getName());
    }

    public function testSetterTypeDeclarationWinsOverDocblock(): void
    {
        [$hasProperty, $accessor, $type] = $this->inspect(InspectSetterTypeDto::class, 'count');

        $this->assertTrue($hasProperty);
        $this->assertInstanceOf(ReflectionMethod::class, $accessor);
        // setter 参数声明 int 优先于 @param string
        $this->assertSame('int', $type);
    }

    public function testSetterWithoutTypeFallsBackToParamDocblock(): void
    {
        [, $accessor, $type] = $this->inspect(InspectSetterDocblockDto::class, 'list');

        $this->assertInstanceOf(ReflectionMethod::class, $accessor);
        // setter @param 复用 phpdocumentor 命名空间解析与类型归一化
        $this->assertSame('\HyperfTest\DTO\Request\Address[]', $type);
    }

    public function testSetterWithoutTypeAndDocblockReturnsNullType(): void
    {
        [$hasProperty, $accessor, $type, $isNullable] = $this->inspect(InspectSetterUntypedDto::class, 'remark');

        $this->assertTrue($hasProperty);
        $this->assertInstanceOf(ReflectionMethod::class, $accessor);
        $this->assertNull($type);
        $this->assertTrue($isNullable);
    }

    public function testPropertyFoundThroughInheritanceChain(): void
    {
        [$hasProperty, $accessor, $type] = $this->inspect(InspectChildDto::class, 'parentName');

        $this->assertTrue($hasProperty);
        $this->assertSame('parentName', $accessor->getName());
        $this->assertSame('string', $type);
    }

    public function testCaseVariantPropertyDoesNotMatch(): void
    {
        [$hasProperty] = $this->inspect(InspectCaseDto::class, 'myfield');

        $this->assertFalse($hasProperty);
    }

    public function testConstructorDocblockIgnoredWhenPropertyHasNoType(): void
    {
        // 与上游一致: 属性无原生类型声明时不采用构造器 @param
        [$hasProperty, $accessor, $type] = $this->inspect(InspectCtorDocblockDto::class, 'code');

        $this->assertTrue($hasProperty);
        $this->assertSame('code', $accessor->getName());
        $this->assertNull($type);
    }

    public function testConstructorDocblockProvidesParamTypeForTypedProperty(): void
    {
        [$hasProperty, $accessor, $type] = $this->inspect(InspectCtorTypedDocblockDto::class, 'code');

        $this->assertTrue($hasProperty);
        $this->assertSame('code', $accessor->getName());
        $this->assertSame('int', $type);
    }

    public function testPromotedPropertyUsesConstructorParamArrayType(): void
    {
        $mapper = $this->makeMapper();
        $mapper->bIgnoreVisibility = true;

        $dto = $mapper->simpleMap(
            json_decode('{"files":[{"value":"test.txt"}]}'),
            InspectPromotedArrayDto::class
        );

        $this->assertInstanceOf(InspectPromotedFileDto::class, $dto->getFiles()[0]);
        $this->assertSame('test.txt', $dto->getFiles()[0]->value);
    }

    public function testNativeSimpleTypeProperty(): void
    {
        [, , $type, $isNullable] = $this->inspect(InspectNativeTypeDto::class, 'age');

        $this->assertSame('int', $type);
        $this->assertFalse($isNullable);
    }

    public function testNativeClassTypePropertyGetsBackslashPrefix(): void
    {
        [, , $type] = $this->inspect(InspectNativeTypeDto::class, 'child');

        $this->assertSame('\HyperfTest\DTO\JsonMapper\InspectChildDto', $type);
    }

    public function testPrivatePropertyWithoutSetterIsNotWritable(): void
    {
        [$hasProperty, $accessor, $type, $isNullable] = $this->inspect(InspectPrivateNoSetterDto::class, 'secret');

        // 存在但不可写: accessor 为 null
        $this->assertTrue($hasProperty);
        $this->assertNull($accessor);
        $this->assertNull($type);
        $this->assertFalse($isNullable);
    }

    public function testPrivatePropertyWithoutSetterIsSilentlyDroppedOnMap(): void
    {
        $mapper = $this->makeMapper();
        $dto = new InspectPrivateNoSetterDto();

        $result = $mapper->simpleMap(['secret' => 'new-value'], $dto);

        $this->assertSame('default', $result->getSecret());
    }

    public function testMissingPropertyReturnsFalse(): void
    {
        [$hasProperty, $accessor, $type, $isNullable] = $this->inspect(InspectNativeTypeDto::class, 'notExists');

        $this->assertFalse($hasProperty);
        $this->assertNull($accessor);
        $this->assertNull($type);
        $this->assertFalse($isNullable);
    }

    public function testArrayTypeAnnotationWinsOverVarDocblock(): void
    {
        $mapper = $this->makeMapper();
        $rc = new ReflectionClass(InspectArrayTypeClassDto::class);
        $property = $rc->getProperty('list');

        $annotations = $mapper->parseAnnotationsNew($rc, $property, $property->getDocComment());

        // ArrayType(类名) 优先于 @var int[]，类数组带反斜杠前缀
        $this->assertSame('\HyperfTest\DTO\Request\Address[]', $annotations['var'][0]);
    }

    public function testNonSetterMethodsAreNotInvokedAsInputFields(): void
    {
        InspectInvalidSettersDto::$staticCalled = false;
        $dto = new InspectInvalidSettersDto();

        $this->makeMapper()->simpleMap([
            'zeroArg' => 'anything',
            'staticSetter' => 'anything',
            'twoRequired' => 'anything',
            'optionalArg' => 'ok',
            'value' => 'prop-value',
        ], $dto);

        $this->assertFalse($dto->zeroArgCalled);
        $this->assertFalse(InspectInvalidSettersDto::$staticCalled);
        $this->assertFalse($dto->twoRequiredCalled);
        $this->assertSame('ok', $dto->optionalValue);
        $this->assertSame('prop-value', $dto->value);
    }

    public function testStandaloneTrueFalseNullTypesFallBackToRawAssignment(): void
    {
        if (PHP_VERSION_ID < 80200) {
            // PHP 8.1 不支持独立的 true/false/null 原生属性类型，验证核心分支行为
            $mapper = new class() extends JsonMapper {
                protected function stringifyReflectionType(\ReflectionType $type, ?ReflectionClass $declaringClass = null): string
                {
                    return 'true';
                }
            };
            $method = new ReflectionMethod(JsonMapper::class, 'inspectProperty');
            [, , $type] = $method->invoke($mapper, new ReflectionClass(InspectNativeTypeDto::class), 'age');
            $this->assertNull($type);
            return;
        }

        $dto = eval('return new class { public true $flag; public false $off; public null $empty; public function setFlag(true $v): void { $this->flag = $v; } };');
        $mapper = $this->makeMapper();
        $mapper->simpleMap(['flag' => true, 'off' => false, 'empty' => null], $dto);

        $this->assertTrue($dto->flag);
        $this->assertFalse($dto->off);
        $this->assertNull($dto->empty);
    }

    public function testSetterOnlyAcronymFieldNamesFollowJavaBeansDecapitalize(): void
    {
        $mapper = $this->makeMapper();
        $dto = $mapper->simpleMap([
            'URL' => 'https://example.com',
            'ID' => 42,
            'URLPath' => '/api/v1',
            'userName' => 'alice',
            'a' => 'single',
            'URLConfig' => ['parentName' => 'nested'],
        ], new InspectSetterOnlyAcronymDto());

        $this->assertSame('https://example.com', $dto->bag['URL']);
        $this->assertSame(42, $dto->bag['ID']);
        $this->assertSame('/api/v1', $dto->bag['URLPath']);
        $this->assertSame('alice', $dto->bag['userName']);
        $this->assertSame('single', $dto->bag['a']);
        $this->assertInstanceOf(InspectParentDto::class, $dto->bag['URLConfig']);
        $this->assertSame('nested', $dto->bag['URLConfig']->parentName);

        // 旧畸形键 uRL 不再命中 setURL
        $dtoOldKey = $mapper->simpleMap(['uRL' => 'https://ignored.test'], new InspectSetterOnlyAcronymDto());
        $this->assertArrayNotHasKey('URL', $dtoOldKey->bag);

        $nested = $mapper->getSetterOnlyNestedProperties(InspectSetterOnlyAcronymDto::class);
        $this->assertArrayHasKey('URLConfig', $nested);
        $this->assertArrayNotHasKey('uRLConfig', $nested);
    }

    private function makeMapper(): JsonMapper
    {
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;
        $mapper->bStrictNullTypes = false;
        return $mapper;
    }

    /**
     * @return array [bool, null|ReflectionMethod|\ReflectionProperty, null|string, bool]
     */
    private function inspect(string $class, string $name): array
    {
        $method = new ReflectionMethod(JsonMapper::class, 'inspectProperty');
        return $method->invoke($this->makeMapper(), new ReflectionClass($class), $name);
    }
}

class InspectPublicAliasDto
{
    #[JSONField('user_name')]
    public string $name = '';
}

class InspectAliasDto
{
    private string $name = '';

    public function getName(): string
    {
        return $this->name;
    }

    // 3.x 遗留方法：4.0 不再识别或调用该私有别名 setter。
    private function _set_dto_alias_c56f5648d4c0e137f9de3dfc7a54d55b(string $param): void
    {
        $this->name = $param;
    }
}

class InspectSetterTypeDto
{
    private int $count = 0;

    /**
     * @param string $n
     */
    public function setCount(int $n): void
    {
        $this->count = $n;
    }
}

class InspectSetterDocblockDto
{
    private array $list = [];

    /**
     * @param Address[] $list
     */
    public function setList(array $list): void
    {
        $this->list = $list;
    }
}

class InspectSetterUntypedDto
{
    private $remark;

    public function setRemark($remark): void
    {
        $this->remark = $remark;
    }
}

class InspectParentDto
{
    public string $parentName = '';
}

class InspectChildDto extends InspectParentDto
{
}

class InspectCaseDto
{
    public string $myField = '';
}

class InspectCtorDocblockDto
{
    public $code;

    /**
     * @param int $code
     */
    public function __construct($code = 0)
    {
        $this->code = $code;
    }
}

class InspectCtorTypedDocblockDto
{
    /**
     * @param int $code 状态码
     */
    public function __construct(public int $code = 0)
    {
    }

    public function getCode(): int
    {
        return $this->code;
    }
}

class InspectPromotedArrayDto
{
    /**
     * @param InspectPromotedFileDto[] $files
     */
    public function __construct(private array $files)
    {
    }

    public function getFiles(): array
    {
        return $this->files;
    }
}

class InspectPromotedFileDto
{
    public string $value = '';
}

class InspectNativeTypeDto
{
    public int $age = 0;

    public ?InspectChildDto $child = null;
}

class InspectPrivateNoSetterDto
{
    private string $secret = 'default';

    public function getSecret(): string
    {
        return $this->secret;
    }
}

class InspectArrayTypeClassDto
{
    /**
     * @var int[]
     */
    #[ArrayType(Address::class)]
    public array $list = [];
}

class InspectInvalidSettersDto
{
    public static bool $staticCalled = false;

    public bool $zeroArgCalled = false;

    public bool $twoRequiredCalled = false;

    public ?string $optionalValue = null;

    public string $value = '';

    public function setZeroArg(): void
    {
        $this->zeroArgCalled = true;
    }

    public static function setStaticSetter(string $val): void
    {
        self::$staticCalled = true;
    }

    public function setTwoRequired(int $a, int $b): void
    {
        $this->twoRequiredCalled = true;
    }

    public function setOptionalArg(?string $val = null): void
    {
        $this->optionalValue = $val;
    }

    public function setValue(): void
    {
        $this->zeroArgCalled = true;
    }
}

class InspectSetterOnlyAcronymDto
{
    public array $bag = [];

    public function setURL(string $url): void
    {
        $this->bag['URL'] = $url;
    }

    public function setID(int $id): void
    {
        $this->bag['ID'] = $id;
    }

    public function setURLPath(string $path): void
    {
        $this->bag['URLPath'] = $path;
    }

    public function setUserName(string $name): void
    {
        $this->bag['userName'] = $name;
    }

    public function setA(string $a): void
    {
        $this->bag['a'] = $a;
    }

    public function setURLConfig(InspectParentDto $config): void
    {
        $this->bag['URLConfig'] = $config;
    }
}
