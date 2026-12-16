<?php

declare(strict_types=1);

namespace HyperfTest\DTO;

use ArrayObject;
use Hyperf\Context\ApplicationContext;
use Hyperf\DTO\Annotation\ArrayType;
use Hyperf\DTO\Annotation\JSONField;
use Hyperf\DTO\Annotation\Validation\Confirmed;
use Hyperf\DTO\Annotation\Validation\Integer;
use Hyperf\DTO\Annotation\Validation\Max;
use Hyperf\DTO\Annotation\Validation\Required;
use Hyperf\DTO\Annotation\Validation\RequiredIf;
use Hyperf\DTO\Annotation\Validation\Validation as CustomValidation;
use Hyperf\DTO\DtoCommon;
use Hyperf\DTO\DtoValidation;
use Hyperf\DTO\Mapper;
use Hyperf\DTO\Scan\PropertyEnum;
use Hyperf\DTO\Scan\PropertyManager;
use Hyperf\DTO\Scan\ValidationManager;
use Hyperf\Validation\ValidationException;
use Mockery as m;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use RuntimeException;

/**
 * DtoValidation::validateResolved 全分支测试（含嵌套递归验证）.
 *
 * @internal
 * @coversNothing
 */
class DtoValidationTest extends AbstractTestCase
{
    protected function tearDown(): void
    {
        // 复位全局静态开关，避免污染其他用例
        DtoValidation::$isValidationCustomAttributes = false;
        parent::tearDown();
    }

    public function testNonArrayDataThrowsValidationException(): void
    {
        $dtoValidation = $this->makeDtoValidation();

        try {
            $dtoValidation->validate(ValidationChildDto::class, 'scalar-string');
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertSame(
                ['data' => ['Class: ' . ValidationChildDto::class . ' - expected an object/array, got string']],
                $e->errors()
            );
        }
    }

    public function testObjectDataThrowsValidationException(): void
    {
        $dtoValidation = $this->makeDtoValidation();

        try {
            $dtoValidation->validate(ValidationChildDto::class, new ArrayObject(['x' => 'filled']));
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('data', $e->errors());
            $this->assertStringContainsString('expected an object/array', $e->errors()['data'][0]);
        }
    }

    public function testNullDataIsValidatedAsEmptyArray(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $dtoValidation = $this->makeDtoValidation();

        try {
            $dtoValidation->validate(ValidationChildDto::class, null);
            $this->fail('Expected required rules to validate an empty body.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('x', $e->errors());
        }
    }

    public function testNonClassTypeNamesAreIgnored(): void
    {
        $dtoValidation = $this->makeDtoValidation();

        foreach (['array', 'mixed', 'object', 'iterable'] as $typeName) {
            $dtoValidation->validate($typeName, []);
        }

        $this->assertTrue(true);
    }

    public function testClassWithoutRulesStillValidatesNestedObjects(): void
    {
        // B1 已修复: 类自身无 rule 时不再早退，嵌套对象的验证独立生效
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationNoRuleParentDto::class);

        $dtoValidation = $this->makeDtoValidation($propertyManager);

        // 父类无 rule，嵌套 child.x 为空串违反 required → 递归触发 ValidationException
        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationNoRuleParentDto::class, ['child' => ['x' => '']]);
    }

    public function testFailedRuleThrowsValidationException(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $dtoValidation = $this->makeDtoValidation();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The given data was invalid');
        $dtoValidation->validate(ValidationChildDto::class, ['x' => '']);
    }

    public function testValidDataPasses(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $dtoValidation = $this->makeDtoValidation();

        $dtoValidation->validate(ValidationChildDto::class, ['x' => 'filled']);
        $this->assertTrue(true);
    }

    public function testLeadingBackslashClassNameStillValidatesRules(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $dtoValidation = $this->makeDtoValidation();

        $this->expectException(ValidationException::class);
        $dtoValidation->validate('\\' . ValidationChildDto::class, ['x' => '']);
    }

    public function testAliasRulesIgnorePropertyNameInput(): void
    {
        $this->prepareAliasScalarRules();
        $dtoValidation = $this->makeDtoValidation();

        $dtoValidation->validate(ValidationAliasScalarDto::class, ['userName' => 'ok']);
        $dtoValidation->validate(ValidationAliasScalarDto::class, ['userName' => 'TOO-LONG-VALUE']);
        $this->assertTrue(true);
    }

    public function testNonPrimarySetterKeysAreIgnored(): void
    {
        $this->prepareSetterVariantRules();
        $dtoValidation = $this->makeDtoValidation();

        foreach (['user_name', 'user-name', ' userName', 'UserName'] as $key) {
            $dtoValidation->validate(ValidationSetterVariantDto::class, [$key => 'ok']);
            $dtoValidation->validate(ValidationSetterVariantDto::class, [$key => 'TOO-LONG-VALUE']);
        }

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationSetterVariantDto::class, ['userName' => 'TOO-LONG-VALUE']);
    }

    public function testPropertyNameKeyWinsOverEquivalentSetterKey(): void
    {
        $this->prepareSetterVariantRules();
        $dtoValidation = $this->makeDtoValidation();

        // userName 是主键，user_name 是非主键输入，不参与验证。
        $dtoValidation->validate(ValidationSetterVariantDto::class, [
            'userName' => 'ok',
            'user_name' => 'TOO-LONG-VALUE',
        ]);

        $this->assertTrue(true);
    }

    public function testAcronymSetterOnlyValidatesPrimaryKey(): void
    {
        (new Integer())->collectProperty(ValidationAcronymSetterDto::class, 'id');
        (new Max(5))->collectProperty(ValidationAcronymSetterDto::class, 'id');
        (new ValidationManager())->generateValidation(ValidationAcronymSetterDto::class, 'id');
        $dtoValidation = $this->makeDtoValidation();

        $dtoValidation->validate(ValidationAcronymSetterDto::class, ['ID' => 3]);
        $dtoValidation->validate(ValidationAcronymSetterDto::class, ['ID' => 7]);
        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationAcronymSetterDto::class, ['id' => 7]);
    }

    public function testPascalPropertyOnlyValidatesPrimaryKey(): void
    {
        (new Max(5))->collectProperty(ValidationPascalPropertyDto::class, 'UserName');
        (new ValidationManager())->generateValidation(ValidationPascalPropertyDto::class, 'UserName');
        $dtoValidation = $this->makeDtoValidation();

        $dtoValidation->validate(ValidationPascalPropertyDto::class, ['user_name' => 'TOO-LONG-VALUE']);
        $dtoValidation->validate(ValidationPascalPropertyDto::class, ['user-name' => 'TOO-LONG-VALUE']);
        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationPascalPropertyDto::class, ['UserName' => 'TOO-LONG-VALUE']);
    }

    public function testHeaderPropertyOnlyValidatesPrimaryKey(): void
    {
        (new Max(5))->collectProperty(ValidationHeaderPropertyDto::class, 'xRequestId');
        (new ValidationManager())->generateValidation(ValidationHeaderPropertyDto::class, 'xRequestId');
        $dtoValidation = $this->makeDtoValidation();

        $dtoValidation->validate(ValidationHeaderPropertyDto::class, ['XRequestId' => 'TOO-LONG-VALUE']);
        $dtoValidation->validate(ValidationHeaderPropertyDto::class, ['x-request-id' => 'TOO-LONG-VALUE']);
        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationHeaderPropertyDto::class, ['xRequestId' => 'TOO-LONG-VALUE']);
    }

    public function testPrimaryHeaderKeyIsValidatedWhenVariantAlsoPresent(): void
    {
        (new Max(5))->collectProperty(ValidationHeaderPropertyDto::class, 'xRequestId');
        (new ValidationManager())->generateValidation(ValidationHeaderPropertyDto::class, 'xRequestId');
        $dtoValidation = $this->makeDtoValidation();

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationHeaderPropertyDto::class, [
            'x-request-id' => 'ok',
            'xRequestId' => 'TOO-LONG-VALUE',
        ]);
    }

    public function testHyphenatedAliasValidationUsesWireKey(): void
    {
        // 连字符别名合法化后，验证规则键使用线上键名（x-token），大小写变体不参与
        (new JSONField('x-token'))->collectProperty(ValidationHyphenAliasDto::class, 'xToken');
        (new Max(5))->collectProperty(ValidationHyphenAliasDto::class, 'xToken');
        (new ValidationManager())->generateValidation(ValidationHyphenAliasDto::class, 'xToken');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationHyphenAliasDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $dtoValidation->validate(ValidationHyphenAliasDto::class, ['x-token' => 'abc']);
        // 别名即 primaryKey：xToken 变体即使超长也不参与验证
        $dtoValidation->validate(ValidationHyphenAliasDto::class, ['xToken' => 'TOO-LONG-VALUE']);
        $this->assertTrue(true);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationHyphenAliasDto::class, ['x-token' => 'TOO-LONG-VALUE']);
    }

    public function testNestedObjectValidatedRecursively(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $this->prepareRules(ValidationParentDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationParentDto::class);

        $dtoValidation = $this->makeDtoValidation($propertyManager);

        // 父类 rule 通过（name 非空），嵌套 child.x 为空串 → 递归触发 ValidationException
        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationParentDto::class, ['name' => 'ok', 'child' => ['x' => '']]);
    }

    public function testNestedObjectWithAliasValidatedRecursively(): void
    {
        // B2 已修复: 嵌套递归优先取 JSONField 别名键（与 rule 键一致），
        // 按别名键入的非法嵌套数据会触发 ValidationException
        $this->prepareRules(ValidationChildDto::class, 'x');
        $this->prepareRules(ValidationAliasParentDto::class, 'name');
        (new JSONField('childData'))->collectProperty(ValidationAliasParentDto::class, 'child');

        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationAliasParentDto::class);

        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationAliasParentDto::class, ['name' => 'ok', 'childData' => ['x' => '']]);
    }

    public function testNestedObjectWithAliasIgnoresPropertyNameKey(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $this->prepareRules(ValidationAliasParentDto::class, 'name');
        (new JSONField('childData'))->collectProperty(ValidationAliasParentDto::class, 'child');

        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationAliasParentDto::class);

        $dtoValidation = $this->makeDtoValidation($propertyManager);
        $dtoValidation->validate(ValidationAliasParentDto::class, ['name' => 'ok', 'child' => ['x' => '']]);

        $this->assertTrue(true);
    }

    public function testNestedAliasValueWinsOverPropertyName(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $this->prepareRules(ValidationAliasParentDto::class, 'name');
        (new JSONField('childData'))->collectProperty(ValidationAliasParentDto::class, 'child');

        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationAliasParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        // 只读取主键 childData；属性名 child 作为非主键忽略。
        $dtoValidation->validate(ValidationAliasParentDto::class, [
            'name' => 'ok',
            'childData' => ['x' => 'ok'],
            'child' => ['x' => ''],
        ]);

        $this->assertTrue(true);
    }

    public function testNestedClassArrayValidatedPerItem(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $this->prepareRules(ValidationArrayParentDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationArrayParentDto::class);

        $dtoValidation = $this->makeDtoValidation($propertyManager);

        // 第二项 x 为空串 → 逐项递归时在第二项抛出
        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationArrayParentDto::class, [
            'name' => 'ok',
            'children' => [['x' => 'ok'], ['x' => '']],
        ]);
    }

    public function testEmptyNestedDataStillValidatesRecursively(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $this->prepareRules(ValidationParentDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationParentDto::class);

        $dtoValidation = $this->makeDtoValidation($propertyManager);
        // child 为空对象时也应执行子类的 required 规则
        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationParentDto::class, ['name' => 'ok', 'child' => []]);
    }

    public function testValidateReturnsImmediatelyWithoutValidatorFactory(): void
    {
        // 容器无 ValidatorFactoryInterface → validate 直接返回，不执行任何验证
        $container = m::mock(ContainerInterface::class);
        $container->shouldReceive('has')->withAnyArgs()->andReturn(false);
        ApplicationContext::setContainer($container);

        $this->prepareRules(ValidationChildDto::class, 'x');
        $dtoValidation = new DtoValidation($this->makePropertyManager(), new ValidationManager());

        $dtoValidation->validate(ValidationChildDto::class, ['x' => '']);
        $dtoValidation->validate(ValidationChildDto::class, 'scalar-string');
        $dtoValidation->validate(ValidationChildDto::class, array_fill(0, 1025, 'x'));
        $this->assertTrue(true);
    }

    public function testCustomAttributesPassedToValidatorWhenEnabled(): void
    {
        $this->prepareRules(ValidationAttrDto::class, 'name');

        // 白盒播种 messages/attributes（ValidationManager 无公开 setter）
        $contentProperty = new ReflectionProperty(ValidationManager::class, 'content');
        $content = $contentProperty->getValue();
        $content[ValidationAttrDto::class]['messages'] = ['name.required' => 'The :attribute is missing'];
        $content[ValidationAttrDto::class]['attributes'] = ['name' => 'User Name'];
        $contentProperty->setValue(null, $content);

        DtoValidation::$isValidationCustomAttributes = true;
        $dtoValidation = $this->makeDtoValidation();

        try {
            $dtoValidation->validate(ValidationAttrDto::class, ['name' => '']);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            // attributes 生效：消息中的 :attribute 被替换为 'User Name'
            $this->assertStringContainsString('The User Name is missing', $e->getMessage());
        }
    }

    public function testCustomAttributesIgnoredWhenDisabled(): void
    {
        $this->prepareRules(ValidationAttrDto::class, 'name');

        $contentProperty = new ReflectionProperty(ValidationManager::class, 'content');
        $content = $contentProperty->getValue();
        $content[ValidationAttrDto::class]['messages'] = ['name.required' => 'The :attribute is missing'];
        $content[ValidationAttrDto::class]['attributes'] = ['name' => 'User Name'];
        $contentProperty->setValue(null, $content);

        // 开关关闭（默认）：attributes 不传给验证器，:attribute 回退为字段名
        $dtoValidation = $this->makeDtoValidation();

        try {
            $dtoValidation->validate(ValidationAttrDto::class, ['name' => '']);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('The name is missing', $e->getMessage());
        }
    }

    public function testValidationErrorsUseExternalAliasForPrimaryKey(): void
    {
        $this->prepareAliasScalarRules();
        $dtoValidation = $this->makeDtoValidation();
        $dtoValidation->validate(ValidationAliasScalarDto::class, ['userName' => 'TOO-LONG-VALUE']);

        try {
            $dtoValidation->validate(ValidationAliasScalarDto::class, ['user_name' => 'TOO-LONG-VALUE']);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('user_name', $e->errors());
            $this->assertArrayNotHasKey('userName', $e->errors());
        }
    }

    public function testAliasValueWinsOverPropertyNameInput(): void
    {
        $this->prepareAliasScalarRules();
        $dtoValidation = $this->makeDtoValidation();

        // 只读取主键 user_name；属性名 userName 作为非主键忽略。
        $dtoValidation->validate(ValidationAliasScalarDto::class, [
            'user_name' => 'ok',
            'userName' => 'TOO-LONG-VALUE',
        ]);

        $this->assertTrue(true);
    }

    public function testNullItemsInNestedClassArrayAreSkipped(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $this->prepareRules(ValidationArrayParentDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationArrayParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $dtoValidation->validate(ValidationArrayParentDto::class, [
            'name' => 'ok',
            'children' => [null, ['x' => 'ok']],
        ]);
        $this->assertTrue(true);
    }

    public function testScalarElementsInSetterDeclaredClassArrayAreSkipped(): void
    {
        $dtoValidation = $this->makeDtoValidation();

        // Status[] 的叶子是标量/枚举值，不应按 DTO 递归验证
        $dtoValidation->validate(ValidationEnumArrayDto::class, [
            'statuses' => ['on', 'off'],
        ]);

        $dto = Mapper::map(['statuses' => ['on', 'off']], new ValidationEnumArrayDto());
        $this->assertSame([ValidationStatusEnum::ON, ValidationStatusEnum::OFF], $dto->getStatuses());
    }

    public function testSetterBackedArrayTypeAttributeValidatesChildren(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationSetterArrayTypeDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $dtoValidation->validate(ValidationSetterArrayTypeDto::class, [
            'items' => [['x' => 'ok']],
        ]);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationSetterArrayTypeDto::class, [
            'items' => [['x' => '']],
        ]);
    }

    public function testUntypedPropertyArrayTypeWithSetterValidatesAndMapsChildren(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationUntypedArrayTypeDto::class);
        $property = $propertyManager->getProperty(ValidationUntypedArrayTypeDto::class, 'items');
        $this->assertSame(ValidationChildDto::class, $property->arrClassName);
        $this->assertSame(1, $property->arrayDepth);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $input = ['items' => [['x' => 'ok']]];
        $dtoValidation->validate(ValidationUntypedArrayTypeDto::class, $input);
        $dto = Mapper::map($input, new ValidationUntypedArrayTypeDto());
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getItems()[0]);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationUntypedArrayTypeDto::class, ['items' => [['x' => '']]]);
    }

    public function testNullableSetterClassArrayDocblockValidatesAndMapsChildren(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationNullableSetterArrayDto::class);
        $property = $propertyManager->getProperty(ValidationNullableSetterArrayDto::class, 'items');
        $this->assertSame(ValidationChildDto::class, $property->arrClassName);
        $this->assertSame(1, $property->arrayDepth);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $input = ['items' => [['x' => 'ok']]];
        $dtoValidation->validate(ValidationNullableSetterArrayDto::class, $input);
        $dto = Mapper::map($input, new ValidationNullableSetterArrayDto());
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getItems()[0]);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationNullableSetterArrayDto::class, ['items' => [['x' => '']]]);
    }

    public function testUnreadableUntypedNestedPropertyIsIgnoredByValidationAndMapping(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationUnreadableUntypedDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);
        $input = ['items' => [['x' => '']]];

        $dtoValidation->validate(ValidationUnreadableUntypedDto::class, $input);
        $dto = Mapper::map($input, new ValidationUnreadableUntypedDto());

        $this->assertSame([], $dto->getItems());
    }

    public function testUntypedNestedDocblockWithUntypedSetterValidatesAndMaps(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationUntypedNestedSetterDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $input = ['kid' => ['x' => 'ok']];
        $dtoValidation->validate(ValidationUntypedNestedSetterDto::class, $input);
        $dto = Mapper::map($input, new ValidationUntypedNestedSetterDto());
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getKid());

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationUntypedNestedSetterDto::class, ['kid' => ['x' => '']]);
    }

    public function testMixedSetterKeepsUntypedArrayTypeValidationAndMapping(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationUntypedMixedArrayDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $input = ['items' => [['x' => 'ok']]];
        $dtoValidation->validate(ValidationUntypedMixedArrayDto::class, $input);
        $dto = Mapper::map($input, new ValidationUntypedMixedArrayDto());
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getItems()[0]);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationUntypedMixedArrayDto::class, ['items' => [['x' => '']]]);
    }

    public function testVariadicClassSetterUsesClassArrayValidationAndMapping(): void
    {
        (new JSONField('display_name'))->collectProperty(ValidationVariadicChildDto::class, 'name');
        $this->prepareRules(ValidationVariadicChildDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationVariadicParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $input = ['children' => [['display_name' => 'ok'], ['display_name' => 'ok2']]];
        $dtoValidation->validate(ValidationVariadicParentDto::class, $input);

        $dto = Mapper::map($input, new ValidationVariadicParentDto());
        $this->assertInstanceOf(ValidationVariadicChildDto::class, $dto->getChildren()[0]);
        $this->assertSame('ok', $dto->getChildren()[0]->name);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationVariadicParentDto::class, [
            'children' => [['display_name' => '']],
        ]);
    }

    public function testSetterOnlyNestedDtoIsValidatedAndMapped(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationSetterOnlyParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        // child 只有 setter、无同名声明属性，映射计划补充发现后同样递归验证
        $input = ['child' => ['x' => 'ok']];
        $dtoValidation->validate(ValidationSetterOnlyParentDto::class, $input);
        $dto = Mapper::map($input, new ValidationSetterOnlyParentDto());
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getChild());
        $this->assertSame('ok', $dto->getChild()->x);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationSetterOnlyParentDto::class, ['child' => ['x' => '']]);
    }

    public function testSetterOnlyVariadicArrayIsValidatedAndMapped(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationSetterOnlyItemsDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $input = ['items' => [['x' => 'ok'], ['x' => 'ok2']]];
        $dtoValidation->validate(ValidationSetterOnlyItemsDto::class, $input);
        $dto = Mapper::map($input, new ValidationSetterOnlyItemsDto());
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getItems()[0]);

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationSetterOnlyItemsDto::class, ['items' => [['x' => '']]]);
    }

    public function testNonArrayValueForClassArrayIsLeftToParentRules(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $this->prepareRules(ValidationArrayParentDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationArrayParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        // children 声明为 Child[]，标量输入交给父级规则，不抛未捕获 DtoException
        $dtoValidation->validate(ValidationArrayParentDto::class, [
            'name' => 'ok',
            'children' => 'not-an-array',
        ]);

        $this->assertTrue(true);
    }

    public function testMultiDimensionalClassArrayValidatesLeafItems(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationMultiArrayParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $dtoValidation->validate(ValidationMultiArrayParentDto::class, [
            'groups' => [[['x' => 'ok'], null]],
        ]);
        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationMultiArrayParentDto::class, [
            'groups' => [[['x' => '']]],
        ]);
    }

    public function testCustomKeyErrorsUseExternalAliasAndKeepArrayIndex(): void
    {
        (new JSONField('user_ids'))->collectProperty(ValidationCustomKeyAliasDto::class, 'ids');
        (new CustomValidation('integer', 'The :attribute must be an integer', 'user_ids.*'))->collectProperty(ValidationCustomKeyAliasDto::class, 'ids');
        (new ValidationManager())->generateValidation(ValidationCustomKeyAliasDto::class, 'ids');
        $dtoValidation = $this->makeDtoValidation();

        try {
            $dtoValidation->validate(ValidationCustomKeyAliasDto::class, ['user_ids' => [1, 'invalid']]);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('user_ids.1', $e->errors());
            $this->assertStringContainsString('user_ids', $e->getMessage());
        }
    }

    public function testCrossFieldRuleUsesPrimaryKeyReference(): void
    {
        (new JSONField('contact_type'))->collectProperty(ValidationCrossFieldDto::class, 'type');
        (new JSONField('contact_value'))->collectProperty(ValidationCrossFieldDto::class, 'value');
        (new RequiredIf('contact_type', 'email', 'The :attribute is required when :other is :value'))->collectProperty(ValidationCrossFieldDto::class, 'value');
        (new ValidationManager())->generateValidation(ValidationCrossFieldDto::class, 'value');
        $dtoValidation = $this->makeDtoValidation();

        $dtoValidation->validate(ValidationCrossFieldDto::class, ['contact_type' => 'phone']);
        try {
            $dtoValidation->validate(ValidationCrossFieldDto::class, [
                'contact_type' => 'email',
                'contact_value' => '',
            ]);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('contact_value', $e->errors());
            $this->assertStringContainsString('contact type', $e->getMessage());
        }
    }

    public function testInheritedPrivateNestedPropertyIsNotValidated(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationInheritedPrivateChildDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $dtoValidation->validate(ValidationInheritedPrivateChildDto::class, ['secret' => 'not-an-object']);
        $dtoValidation->validate(ValidationInheritedPrivateChildDto::class, ['secret' => ['x' => '']]);

        $this->assertTrue(true);
    }

    public function testInheritedPrivatePropertyWithPublicSetterIsValidatedAndMapped(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationInheritedSetterChildDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $input = ['child' => ['x' => 'ok']];
        $dtoValidation->validate(ValidationInheritedSetterChildDto::class, $input);
        $dto = Mapper::map($input, new ValidationInheritedSetterChildDto());
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getChild());

        $this->expectException(ValidationException::class);
        $dtoValidation->validate(ValidationInheritedSetterChildDto::class, ['child' => ['x' => '']]);
    }

    public function testValidationAttributeTranslationsUsePrimaryKey(): void
    {
        $this->prepareAliasScalarRules();
        $dtoValidation = $this->makeDtoValidation(null, [
            'validation' => ['attributes' => ['user_name' => 'Wire Name']],
        ]);

        try {
            $dtoValidation->validate(ValidationAliasScalarDto::class, ['user_name' => 'TOO-LONG-VALUE']);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertSame('The Wire Name is too long', $e->errors()['user_name'][0]);
        }
    }

    public function testValidationErrorsPreserveValidatorFailedRules(): void
    {
        $this->prepareAliasScalarRules();
        $dtoValidation = $this->makeDtoValidation();

        try {
            $dtoValidation->validate(ValidationAliasScalarDto::class, ['user_name' => 'TOO-LONG-VALUE']);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('user_name', $e->errors());
            $this->assertArrayHasKey('user_name', $e->validator->failed());
        }
    }

    public function testBroadSetterTypesKeepDeclaredNestedMetadata(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationBroadSetterDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        foreach (['items', 'groups', 'child'] as $field) {
            $value = $field === 'child' ? ['x' => ''] : [['x' => '']];
            try {
                $dtoValidation->validate(ValidationBroadSetterDto::class, [$field => $value]);
                $this->fail("Expected nested validation for {$field} was not triggered.");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }

        $input = [
            'items' => [['x' => 'ok']],
            'groups' => [['x' => 'ok']],
            'child' => ['x' => 'ok'],
        ];
        $dtoValidation->validate(ValidationBroadSetterDto::class, $input);
        $dto = Mapper::map($input, new ValidationBroadSetterDto());
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getItems()[0]);
        $this->assertInstanceOf(ValidationChildDto::class, $dto->getGroups()[0]);
        $this->assertInstanceOf(ValidationChildDto::class, $dto->child);
    }

    public function testConfirmedUsesPrimaryAndExplicitConfirmationFields(): void
    {
        (new JSONField('password'))->collectProperty(ValidationConfirmedDto::class, 'pwd');
        (new Confirmed())->collectProperty(ValidationConfirmedDto::class, 'pwd');
        (new ValidationManager())->generateValidation(ValidationConfirmedDto::class, 'pwd');
        $dtoValidation = $this->makeDtoValidation();

        $dtoValidation->validate(ValidationConfirmedDto::class, [
            'password' => 'secret',
            'password_confirmation' => 'secret',
        ]);
        $input = ['pwd' => 'secret', 'pwd_confirmation' => 'secret'];
        $dtoValidation->validate(ValidationConfirmedDto::class, $input);
        $this->assertSame('', Mapper::map($input, new ValidationConfirmedDto())->pwd);
        $this->assertTrue(true);

        try {
            $dtoValidation->validate(ValidationConfirmedDto::class, [
                'password' => 'secret',
                'password_confirmation' => 'different',
            ]);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('password', $e->errors());
        }
    }

    public function testEnsureRulesSkipsRulesGeneratedAtStartup(): void
    {
        (new Required())->collectProperty(ValidationGeneratedMarkerSkippedDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationGeneratedMarkerSkippedDto::class);
        $validationManager = new CountingGeneratedValidationManager();
        $validationManager->generateValidation(ValidationGeneratedMarkerSkippedDto::class, 'name');
        $validationManager->markGenerated(ValidationGeneratedMarkerSkippedDto::class);

        $dtoValidation = $this->makeDtoValidation($propertyManager, [], $validationManager);
        $dtoValidation->validate(ValidationGeneratedMarkerSkippedDto::class, ['name' => 'ok']);

        $this->assertSame(
            1,
            $validationManager->generateCounts[ValidationGeneratedMarkerSkippedDto::class]['name'] ?? 0
        );
    }

    public function testEnsureRulesMarksGeneratedForLaterInstances(): void
    {
        (new Required())->collectProperty(ValidationGeneratedMarkerRetryDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $validationManager = new CountingGeneratedValidationManager();

        $first = $this->makeDtoValidation($propertyManager, [], $validationManager);
        $first->validate(ValidationGeneratedMarkerRetryDto::class, ['name' => 'ok']);
        $count = $validationManager->generateCounts[ValidationGeneratedMarkerRetryDto::class]['name'] ?? 0;

        $this->assertGreaterThan(0, $count);
        $this->assertTrue($validationManager->isGenerated(ValidationGeneratedMarkerRetryDto::class));

        // 新 DtoValidation 实例共享同一个 ValidationManager：静态标记应让第二次验证跳过生成。
        $second = $this->makeDtoValidation($this->makePropertyManager(), [], $validationManager);
        $second->validate(ValidationGeneratedMarkerRetryDto::class, ['name' => 'ok']);

        $this->assertSame(
            $count,
            $validationManager->generateCounts[ValidationGeneratedMarkerRetryDto::class]['name'] ?? 0
        );
    }

    public function testEnsureRulesDoesNotMarkGeneratedWhenGenerationThrows(): void
    {
        (new Required())->collectProperty(ValidationGeneratedMarkerThrowDto::class, 'name');
        $propertyManager = $this->makePropertyManager();
        $validationManager = new ThrowingGeneratedValidationManager();
        $dtoValidation = $this->makeDtoValidation($propertyManager, [], $validationManager);

        try {
            $dtoValidation->validate(ValidationGeneratedMarkerThrowDto::class, ['name' => 'ok']);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('boom', $exception->getMessage());
        }

        // 生成失败时不能发布“已生成”，否则后续请求会永久跳过规则生成。
        $this->assertFalse($validationManager->isGenerated(ValidationGeneratedMarkerThrowDto::class));
    }

    public function testSelfReferencingNestedObjectWithinMaxDepthPasses(): void
    {
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationRecursiveNodeDto::class);
        $this->prepareRules(ValidationRecursiveNodeDto::class, 'label');
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        // 构造恰好 100 层嵌套（depth = 0..100），应正常通过验证
        $data = ['label' => 'leaf'];
        for ($i = 0; $i < 100; ++$i) {
            $data = ['label' => 'node-' . $i, 'child' => $data];
        }

        $dtoValidation->validate(ValidationRecursiveNodeDto::class, $data);
        $this->assertTrue(true);
    }

    public function testSelfReferencingNestedObjectExceedingMaxDepthThrowsValidationException(): void
    {
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationRecursiveNodeDto::class);
        $this->prepareRules(ValidationRecursiveNodeDto::class, 'label');
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        // 构造 101 层嵌套（depth = 101），应抛出 ValidationException 而非栈溢出
        $data = ['label' => 'leaf'];
        for ($i = 0; $i < 101; ++$i) {
            $data = ['label' => 'node-' . $i, 'child' => $data];
        }

        try {
            $dtoValidation->validate(ValidationRecursiveNodeDto::class, $data);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $expectedKey = implode('.', array_fill(0, 101, 'child'));
            $this->assertArrayHasKey($expectedKey, $e->errors());
            $this->assertStringContainsString('DTO validation nesting too deep (max 100)', $e->errors()[$expectedKey][0]);
        }
    }

    public function testSelfReferencingArrayExceedingMaxDepthThrowsValidationException(): void
    {
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationRecursiveNodeDto::class);
        $this->prepareRules(ValidationRecursiveNodeDto::class, 'label');
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        $data = ['label' => 'leaf'];
        for ($i = 0; $i < 101; ++$i) {
            $data = ['label' => 'node-' . $i, 'children' => [$data]];
        }

        try {
            $dtoValidation->validate(ValidationRecursiveNodeDto::class, $data);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $expectedKey = implode('.', array_fill(0, 101, 'children.0'));
            $this->assertArrayHasKey($expectedKey, $e->errors());
            $this->assertStringContainsString('DTO validation nesting too deep (max 100)', $e->errors()[$expectedKey][0]);
        }
    }

    public function testNestedObjectErrorKeyIncludesParentPath(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationNoRuleParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        try {
            $dtoValidation->validate(ValidationNoRuleParentDto::class, ['child' => ['x' => '']]);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('child.x', $e->errors());
            $this->assertArrayNotHasKey('x', $e->errors());
            $this->assertArrayHasKey('child.x', $e->validator->failed());
        }
    }

    public function testNestedArrayErrorKeyIncludesFieldAndIndex(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationArrayParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        try {
            $dtoValidation->validate(ValidationArrayParentDto::class, [
                'name' => 'parent',
                'children' => [
                    ['x' => 'ok'],
                    ['x' => ''],
                ],
            ]);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('children.1.x', $e->errors());
            $this->assertArrayNotHasKey('x', $e->errors());
            $this->assertArrayHasKey('children.1.x', $e->validator->failed());
        }
    }

    public function testMultiDimensionalNestedArrayErrorKeyIncludesFullPath(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $propertyManager = $this->makePropertyManager();
        $propertyManager->scanClassProperties(ValidationMultiArrayParentDto::class);
        $dtoValidation = $this->makeDtoValidation($propertyManager);

        try {
            $dtoValidation->validate(ValidationMultiArrayParentDto::class, [
                'groups' => [
                    [['x' => 'ok'], ['x' => '']],
                ],
            ]);
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('groups.0.1.x', $e->errors());
            $this->assertArrayHasKey('groups.0.1.x', $e->validator->failed());
        }
    }

    public function testExplicitPathPrefixAppliedForRootDto(): void
    {
        $this->prepareRules(ValidationChildDto::class, 'x');
        $dtoValidation = $this->makeDtoValidation();

        try {
            $dtoValidation->validate(ValidationChildDto::class, ['x' => ''], '2');
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('2.x', $e->errors());
            $this->assertArrayHasKey('2.x', $e->validator->failed());
        }
    }

    // ---------------- 工具方法 ----------------

    private function prepareAliasScalarRules(): void
    {
        (new JSONField('user_name'))->collectProperty(ValidationAliasScalarDto::class, 'userName');
        (new Max(5, 'The :attribute is too long'))->collectProperty(ValidationAliasScalarDto::class, 'userName');
        (new ValidationManager())->generateValidation(ValidationAliasScalarDto::class, 'userName');
    }

    private function prepareSetterVariantRules(): void
    {
        (new Max(5))->collectProperty(ValidationSetterVariantDto::class, 'userName');
        (new ValidationManager())->generateValidation(ValidationSetterVariantDto::class, 'userName');
    }

    /**
     * 为类的指定属性播种 Required 规则并生成验证数据
     */
    private function prepareRules(string $className, string $fieldName): void
    {
        (new Required())->collectProperty($className, $fieldName);
        (new ValidationManager())->generateValidation($className, $fieldName);
    }

    private function makePropertyManager(): PropertyManager
    {
        return new PropertyManager(new DtoCommon(), new PropertyEnum());
    }

    private function makeDtoValidation(?PropertyManager $propertyManager = null, array $translationGroups = [], ?ValidationManager $validationManager = null): DtoValidation
    {
        $this->setContainerWithValidatorFactory($translationGroups);
        return new DtoValidation($propertyManager ?? $this->makePropertyManager(), $validationManager ?? new ValidationManager());
    }
}

class ValidationChildDto
{
    public string $x = '';
}

class ValidationSetterOnlyParentDto
{
    private array $bag = [];

    public function setChild(ValidationChildDto $child): void
    {
        $this->bag['child'] = $child;
    }

    public function getChild(): ?ValidationChildDto
    {
        return $this->bag['child'] ?? null;
    }
}

class ValidationSetterOnlyItemsDto
{
    private array $bag = [];

    public function setItems(ValidationChildDto ...$items): void
    {
        $this->bag['items'] = $items;
    }

    public function getItems(): array
    {
        return $this->bag['items'] ?? [];
    }
}

class ValidationParentDto
{
    public string $name = '';

    public ?ValidationChildDto $child = null;
}

class ValidationNoRuleParentDto
{
    public ?ValidationChildDto $child = null;
}

class ValidationAliasParentDto
{
    public string $name = '';

    public ?ValidationChildDto $child = null;
}

class ValidationAliasScalarDto
{
    public string $userName = '';
}

enum ValidationStatusEnum: string
{
    case ON = 'on';
    case OFF = 'off';
}

class ValidationEnumArrayDto
{
    private array $statuses = [];

    /** @param ValidationStatusEnum[] $statuses */
    public function setStatuses(array $statuses): void
    {
        $this->statuses = $statuses;
    }

    public function getStatuses(): array
    {
        return $this->statuses;
    }
}

class ValidationSetterArrayTypeDto
{
    #[ArrayType(ValidationChildDto::class)]
    private array $items = [];

    public function setItems(array $items): void
    {
        $this->items = $items;
    }

    public function getItems(): array
    {
        return $this->items;
    }
}

class ValidationUntypedArrayTypeDto
{
    #[ArrayType(ValidationChildDto::class)]
    private $items = [];

    public function setItems(array $items): void
    {
        $this->items = $items;
    }

    public function getItems(): array
    {
        return $this->items;
    }
}

class ValidationNullableSetterArrayDto
{
    private array $items = [];

    /** @param null|ValidationChildDto[] $items */
    public function setItems(array $items): void
    {
        $this->items = $items;
    }

    public function getItems(): array
    {
        return $this->items;
    }
}

class ValidationUnreadableUntypedDto
{
    /** @var ValidationChildDto[] */
    private $items = [];

    public function getItems(): array
    {
        return $this->items;
    }
}

class ValidationUntypedNestedSetterDto
{
    /** @var ValidationChildDto */
    private $kid;

    public function setKid($kid): void
    {
        $this->kid = $kid;
    }

    public function getKid()
    {
        return $this->kid;
    }
}

class ValidationUntypedMixedArrayDto
{
    #[ArrayType(ValidationChildDto::class)]
    private $items = [];

    public function setItems(mixed $items): void
    {
        $this->items = $items;
    }

    public function getItems(): array
    {
        return $this->items;
    }
}

class ValidationVariadicChildDto
{
    #[JSONField('display_name')]
    public string $name = '';
}

class ValidationVariadicParentDto
{
    private array $children = [];

    public function setChildren(ValidationVariadicChildDto ...$children): void
    {
        $this->children = $children;
    }

    public function getChildren(): array
    {
        return $this->children;
    }
}

class ValidationSetterVariantDto
{
    private string $userName = '';

    public function setUserName(string $userName): void
    {
        $this->userName = $userName;
    }

    public function getUserName(): string
    {
        return $this->userName;
    }
}

class ValidationAcronymSetterDto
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

class ValidationPascalPropertyDto
{
    public string $UserName = '';
}

class ValidationHeaderPropertyDto
{
    public string $xRequestId = '';
}

class ValidationHyphenAliasDto
{
    #[JSONField('x-token')]
    public string $xToken = '';
}

class ValidationArrayParentDto
{
    public string $name = '';

    /**
     * @var ValidationChildDto[]
     */
    public array $children = [];
}

class ValidationAttrDto
{
    public string $name = '';
}

class ValidationCustomKeyAliasDto
{
    public array $ids = [];
}

class ValidationMultiArrayParentDto
{
    /** @var ValidationChildDto[][] */
    public array $groups = [];
}

class ValidationCrossFieldDto
{
    public string $type = '';

    public string $value = '';
}

class ValidationInheritedPrivateParentDto
{
    private ?ValidationChildDto $secret = null;
}

class ValidationInheritedPrivateChildDto extends ValidationInheritedPrivateParentDto
{
}

class ValidationInheritedSetterParentDto
{
    private ?ValidationChildDto $child = null;

    public function setChild(ValidationChildDto $child): void
    {
        $this->child = $child;
    }

    public function getChild(): ?ValidationChildDto
    {
        return $this->child;
    }
}

class ValidationInheritedSetterChildDto extends ValidationInheritedSetterParentDto
{
}

class ValidationBroadSetterDto
{
    public ?ValidationChildDto $child = null;

    #[ArrayType(ValidationChildDto::class)]
    private array $items = [];

    /** @var ValidationChildDto[] */
    private array $groups = [];

    public function setItems(mixed $items): void
    {
        $this->items = $items;
    }

    public function getItems(): array
    {
        return $this->items;
    }

    public function setGroups(iterable $groups): void
    {
        $this->groups = $groups;
    }

    public function getGroups(): array
    {
        return $this->groups;
    }

    public function setChild(object $child): void
    {
        $this->child = $child;
    }
}

class ValidationConfirmedDto
{
    public string $pwd = '';
}

class ValidationGeneratedMarkerSkippedDto
{
    public string $name = '';
}

class ValidationGeneratedMarkerRetryDto
{
    public string $name = '';
}

class ValidationGeneratedMarkerThrowDto
{
    public string $name = '';
}

class CountingGeneratedValidationManager extends ValidationManager
{
    public array $generateCounts = [];

    public function generateValidation(string $className, string $fieldName): void
    {
        $this->generateCounts[$className][$fieldName] = ($this->generateCounts[$className][$fieldName] ?? 0) + 1;
        parent::generateValidation($className, $fieldName);
    }
}

class ThrowingGeneratedValidationManager extends ValidationManager
{
    public function generateValidation(string $className, string $fieldName): void
    {
        throw new RuntimeException('boom');
    }
}

class ValidationRecursiveNodeDto
{
    public string $label = '';

    public ?ValidationRecursiveNodeDto $child = null;

    #[ArrayType(ValidationRecursiveNodeDto::class)]
    public array $children = [];
}
