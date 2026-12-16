<?php

declare(strict_types=1);

namespace HyperfTest\DTO\Scan;

use Hyperf\ApiDocs\Annotation\ApiModelProperty;
use Hyperf\Di\Annotation\AnnotationCollector;
use Hyperf\DTO\Annotation\JSONField;
use Hyperf\DTO\Annotation\Validation\Exists;
use Hyperf\DTO\Annotation\Validation\Required;
use Hyperf\DTO\Annotation\Validation\Validation;
use Hyperf\DTO\Scan\ValidationManager;
use Hyperf\Validation\Rules\Exists as ExistsRule;
use HyperfTest\DTO\AbstractTestCase;

/**
 * ValidationManager::generateValidation 规则生成测试（PHP 属性键 / customKey / messages 对齐 / attributes / 对象 rule）.
 *
 * @internal
 * @coversNothing
 */
class ValidationManagerAliasTest extends AbstractTestCase
{
    public function testJsonFieldUsedAsRuleAndMessageKey(): void
    {
        (new JSONField('userName'))->collectProperty(VmAliasDto::class, 'name');
        (new Required('名字必填'))->collectProperty(VmAliasDto::class, 'name');

        $manager = new ValidationManager();
        $manager->generateValidation(VmAliasDto::class, 'name');

        $data = $manager->getData(VmAliasDto::class);
        // 验证规则和消息使用外部 primaryKey，与原始输入保持一致。
        $this->assertSame(['required'], $data['rule']['userName']);
        $this->assertSame('名字必填', $data['messages']['userName.required']);
        $this->assertArrayNotHasKey('name', $data['rule']);
    }

    public function testAliasWithoutValidationAnnotationsReturnsEmpty(): void
    {
        (new JSONField('userName'))->collectProperty(VmAliasOnlyDto::class, 'name');

        $manager = new ValidationManager();
        $manager->generateValidation(VmAliasOnlyDto::class, 'name');

        $this->assertSame([], $manager->getData(VmAliasOnlyDto::class));
    }

    public function testCustomKeyUsedAsRuleKey(): void
    {
        (new Validation('integer', '', 'intArr.*'))->collectProperty(VmCustomKeyDto::class, 'intArr');

        $manager = new ValidationManager();
        $manager->generateValidation(VmCustomKeyDto::class, 'intArr');

        $data = $manager->getData(VmCustomKeyDto::class);
        $this->assertSame(['integer'], $data['rule']['intArr.*']);
    }

    public function testCustomKeyDoesNotPolluteFollowingAnnotations(): void
    {
        // B3 已修复: generateValidation 用局部变量做 rule 键，
        // 第一个注解的 customKey 不再污染同一属性后续注解的键
        (new Validation('integer', '', 'items.*'))->collectProperty(VmPollutionDto::class, 'value');
        (new Validation('string'))->collectProperty(VmPollutionDto::class, 'value');

        $manager = new ValidationManager();
        $manager->generateValidation(VmPollutionDto::class, 'value');

        $data = $manager->getData(VmPollutionDto::class);
        $this->assertSame(['integer'], $data['rule']['items.*']);
        $this->assertSame(['string'], $data['rule']['value']);
    }

    public function testMessageKeyUsesRuleNameBeforeColon(): void
    {
        // 带参数的规则 max:5，message 键取冒号前段 'max'
        (new Validation('max:5', 'too big'))->collectProperty(VmColonMessageDto::class, 'value');

        $manager = new ValidationManager();
        $manager->generateValidation(VmColonMessageDto::class, 'value');

        $data = $manager->getData(VmColonMessageDto::class);
        $this->assertSame(['max:5'], $data['rule']['value']);
        $this->assertSame('too big', $data['messages']['value.max']);
    }

    public function testMessagesAlignedByPositionWhenShorterThanRules(): void
    {
        // messages 数量少于规则数量时按位置对齐，缺少的规则无自定义消息
        (new Validation(['string', 'min:5'], ['only-string']))->collectProperty(VmShortMessageDto::class, 'value');

        $manager = new ValidationManager();
        $manager->generateValidation(VmShortMessageDto::class, 'value');

        $data = $manager->getData(VmShortMessageDto::class);
        $this->assertSame(['string', 'min:5'], $data['rule']['value']);
        $this->assertSame('only-string', $data['messages']['value.string']);
        $this->assertArrayNotHasKey('value.min', $data['messages']);
    }

    public function testMessagesAlignedAfterParameterizedArrayRule(): void
    {
        // min:5 之后的 max 消息不能因为整串 explode(':') 而丢失
        (new Validation(
            ['integer', 'min:5', 'max:10'],
            ['必须是整数', '不能小于5', '不能大于10']
        ))->collectProperty(VmLongRuleMessageDto::class, 'value');

        $manager = new ValidationManager();
        $manager->generateValidation(VmLongRuleMessageDto::class, 'value');

        $data = $manager->getData(VmLongRuleMessageDto::class);
        $this->assertSame(['integer', 'min:5', 'max:10'], $data['rule']['value']);
        $this->assertSame('必须是整数', $data['messages']['value.integer']);
        $this->assertSame('不能小于5', $data['messages']['value.min']);
        $this->assertSame('不能大于10', $data['messages']['value.max']);
    }

    public function testMessagesAlignedAfterParameterizedStringRule(): void
    {
        (new Validation('integer|min:5|max:10', '必须是整数|不能小于5|不能大于10'))
            ->collectProperty(VmLongStringRuleMessageDto::class, 'value');

        $manager = new ValidationManager();
        $manager->generateValidation(VmLongStringRuleMessageDto::class, 'value');

        $data = $manager->getData(VmLongStringRuleMessageDto::class);
        $this->assertSame(['integer', 'min:5', 'max:10'], $data['rule']['value']);
        $this->assertSame('必须是整数', $data['messages']['value.integer']);
        $this->assertSame('不能小于5', $data['messages']['value.min']);
        $this->assertSame('不能大于10', $data['messages']['value.max']);
    }

    public function testApiModelPropertyValueWrittenToAttributes(): void
    {
        $this->defineApiModelPropertyStub();

        (new Required())->collectProperty(VmAttributesDto::class, 'name');
        $apiModelProperty = new ApiModelProperty('用户姓名');
        AnnotationCollector::collectProperty(VmAttributesDto::class, 'name', ApiModelProperty::class, $apiModelProperty);

        $manager = new ValidationManager();
        $manager->generateValidation(VmAttributesDto::class, 'name');

        $data = $manager->getData(VmAttributesDto::class);
        $this->assertSame('用户姓名', $data['attributes']['name']);
    }

    public function testApiModelPropertyPrefersPrimaryRuleKeyOverTrailingCustomKey(): void
    {
        $this->defineApiModelPropertyStub();

        (new Required())->collectProperty(VmAttributesCustomKeyDto::class, 'ids');
        (new Validation('integer', '', 'ids.*'))->collectProperty(VmAttributesCustomKeyDto::class, 'ids');
        AnnotationCollector::collectProperty(
            VmAttributesCustomKeyDto::class,
            'ids',
            ApiModelProperty::class,
            new ApiModelProperty('ID列表')
        );

        $manager = new ValidationManager();
        $manager->generateValidation(VmAttributesCustomKeyDto::class, 'ids');

        $data = $manager->getData(VmAttributesCustomKeyDto::class);
        $this->assertSame('ID列表', $data['attributes']['ids']);
        $this->assertArrayNotHasKey('ids.*', $data['attributes']);
    }

    public function testApiModelPropertyPrefersAliasPrimaryKeyOverTrailingCustomKey(): void
    {
        $this->defineApiModelPropertyStub();

        (new JSONField('user_ids'))->collectProperty(VmAttributesAliasCustomKeyDto::class, 'ids');
        (new Required())->collectProperty(VmAttributesAliasCustomKeyDto::class, 'ids');
        (new Validation('integer', '', 'user_ids.*'))->collectProperty(VmAttributesAliasCustomKeyDto::class, 'ids');
        AnnotationCollector::collectProperty(
            VmAttributesAliasCustomKeyDto::class,
            'ids',
            ApiModelProperty::class,
            new ApiModelProperty('用户ID列表')
        );

        $manager = new ValidationManager();
        $manager->generateValidation(VmAttributesAliasCustomKeyDto::class, 'ids');

        $data = $manager->getData(VmAttributesAliasCustomKeyDto::class);
        $this->assertSame('用户ID列表', $data['attributes']['user_ids']);
        $this->assertArrayNotHasKey('user_ids.*', $data['attributes']);
    }

    public function testApiModelPropertyFallsBackToCustomKeyWhenNoPrimaryRuleExists(): void
    {
        $this->defineApiModelPropertyStub();

        (new Validation('integer', '', 'ids.*'))->collectProperty(VmAttributesCustomKeyOnlyDto::class, 'ids');
        AnnotationCollector::collectProperty(
            VmAttributesCustomKeyOnlyDto::class,
            'ids',
            ApiModelProperty::class,
            new ApiModelProperty('ID项')
        );

        $manager = new ValidationManager();
        $manager->generateValidation(VmAttributesCustomKeyOnlyDto::class, 'ids');

        $data = $manager->getData(VmAttributesCustomKeyOnlyDto::class);
        $this->assertSame('ID项', $data['attributes']['ids.*']);
    }

    public function testApiModelPropertyWithoutRulesWritesNoAttributes(): void
    {
        $this->defineApiModelPropertyStub();

        // 只有 ApiModelProperty 没有验证注解 → 早退，attributes 不写入
        $apiModelProperty = new ApiModelProperty('用户姓名');
        AnnotationCollector::collectProperty(VmAttributesOnlyDto::class, 'name', ApiModelProperty::class, $apiModelProperty);

        $manager = new ValidationManager();
        $manager->generateValidation(VmAttributesOnlyDto::class, 'name');

        $this->assertSame([], $manager->getData(VmAttributesOnlyDto::class));
    }

    public function testObjectRulePassesThroughUnchanged(): void
    {
        // Exists 等对象 rule（Stringable）不经字符串拆分，原样进入 rule 数组
        (new Exists('users', 'email'))->collectProperty(VmObjectRuleDto::class, 'email');

        $manager = new ValidationManager();
        $manager->generateValidation(VmObjectRuleDto::class, 'email');

        $data = $manager->getData(VmObjectRuleDto::class);
        $this->assertCount(1, $data['rule']['email']);
        $rule = $data['rule']['email'][0];
        $this->assertInstanceOf(ExistsRule::class, $rule);
        $this->assertStringContainsString('exists:users,email', (string) $rule);
    }

    /**
     * tangwei/apidocs 未安装，eval 定义 ApiModelProperty stub 以覆盖 attributes 分支
     */
    private function defineApiModelPropertyStub(): void
    {
        if (! class_exists(ApiModelProperty::class)) {
            eval('namespace Hyperf\ApiDocs\Annotation; class ApiModelProperty { public $value; public function __construct($value = "") { $this->value = $value; } }');
        }
    }
}

class VmAliasDto
{
    public string $name = '';
}

class VmAliasOnlyDto
{
    public string $name = '';
}

class VmCustomKeyDto
{
    public array $intArr = [];
}

class VmPollutionDto
{
    public string $value = '';
}

class VmColonMessageDto
{
    public string $value = '';
}

class VmShortMessageDto
{
    public string $value = '';
}

class VmLongRuleMessageDto
{
    public int $value = 0;
}

class VmLongStringRuleMessageDto
{
    public int $value = 0;
}

class VmAttributesDto
{
    public string $name = '';
}

class VmAttributesOnlyDto
{
    public string $name = '';
}

class VmObjectRuleDto
{
    public string $email = '';
}

class VmAttributesCustomKeyDto
{
    public array $ids = [];
}

class VmAttributesAliasCustomKeyDto
{
    public array $ids = [];
}

class VmAttributesCustomKeyOnlyDto
{
    public array $ids = [];
}
