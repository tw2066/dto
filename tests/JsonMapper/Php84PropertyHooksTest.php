<?php

declare(strict_types=1);

namespace HyperfTest\DTO\JsonMapper;

use Error;
use Hyperf\Context\ApplicationContext;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Contract\StdoutLoggerInterface;
use Hyperf\DTO\Annotation\Dto;
use Hyperf\DTO\Annotation\JSONField;
use Hyperf\DTO\Annotation\Validation\Required;
use Hyperf\DTO\Ast\DtoProxyClass;
use Hyperf\DTO\Ast\DtoVisitor;
use Hyperf\DTO\Ast\PropertyInfo;
use Hyperf\DTO\DtoCommon;
use Hyperf\DTO\DtoConfig;
use Hyperf\DTO\DtoValidation;
use Hyperf\DTO\JsonMapper;
use Hyperf\DTO\Scan\PropertyEnum;
use Hyperf\DTO\Scan\PropertyManager;
use Hyperf\DTO\Scan\ValidationManager;
use Hyperf\Translation\Translator;
use Hyperf\Validation\Contract\ValidatorFactoryInterface;
use Hyperf\Validation\ValidationException;
use Hyperf\Validation\ValidatorFactory;
use HyperfTest\DTO\AbstractTestCase;
use HyperfTest\DTO\Annotation\Validation\FakeTranslatorLoader;
use HyperfTest\DTO\Ast\Fixtures\Php84InheritedHooksChildDto;
use HyperfTest\DTO\Ast\Fixtures\Php84ProxyHooksDto;
use HyperfTest\DTO\JsonMapper\Fixtures\Php84HookNestedChildDto;
use HyperfTest\DTO\JsonMapper\Fixtures\Php84PropertyHooksDto;
use Mockery as m;
use PhpParser\Node\PropertyHook;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionProperty;

/**
 * PHP 8.4 Property Hooks 与非对称可见性适配测试。
 *
 * @internal
 * @coversNothing
 */
class Php84PropertyHooksTest extends AbstractTestCase
{
    public function testBackedAndVirtualPropertyHooksMapping(): void
    {
        $this->requirePhp84Fixtures();

        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'url' => '  https://example.com  ',
            'virtualWrite' => 'hooked',
            // 虚拟只读 get-only 属性不可写，必须静默忽略而不是抛出 read-only Error
            'full' => 'should-not-throw',
            // private hook 属性默认不可写
            'secretUrl' => '  https://secret.test  ',
        ], new Php84PropertyHooksDto());

        $this->assertSame('https://example.com', $dto->url);
        $this->assertSame('from-virtual:hooked', $dto->first);
        $this->assertSame('from-virtual:hooked!', $dto->full);
        $this->assertSame('keep', $dto->readSecretUrl());

        // 开启 bIgnoreVisibility 时，private hook 属性可写入并触发 set hook，但虚拟只读属性仍然不可写
        $ignoreMapper = new JsonMapper();
        $ignoreMapper->bEnforceMapType = false;
        $ignoreMapper->bIgnoreVisibility = true;

        $dto2 = $ignoreMapper->simpleMap([
            'secretUrl' => '  https://secret.test  ',
            'full' => 'still-read-only',
        ], new Php84PropertyHooksDto());

        $this->assertSame('https://secret.test', $dto2->readSecretUrl());
        $this->assertSame('init!', $dto2->full);
    }

    public function testAsymmetricVisibilityIsRespectedUnlessIgnoringVisibility(): void
    {
        $this->requirePhp84Fixtures();

        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;

        $dto = $mapper->simpleMap([
            'privateSetCode' => 'tampered-priv',
            'protectedSetCode' => 'tampered-prot',
        ], new Php84PropertyHooksDto());

        $this->assertSame('init-priv', $dto->privateSetCode);
        $this->assertSame('init-prot', $dto->protectedSetCode);

        $ignoreMapper = new JsonMapper();
        $ignoreMapper->bEnforceMapType = false;
        $ignoreMapper->bIgnoreVisibility = true;

        $dto2 = $ignoreMapper->simpleMap([
            'privateSetCode' => 'allowed-priv',
            'protectedSetCode' => 'allowed-prot',
        ], new Php84PropertyHooksDto());

        $this->assertSame('allowed-priv', $dto2->privateSetCode);
        $this->assertSame('allowed-prot', $dto2->protectedSetCode);
    }

    public function testReadOnlyVirtualAndAsymmetricNestedPropertiesMatchMappingValidation(): void
    {
        $this->requirePhp84Fixtures();

        $propertyManager = new PropertyManager(new DtoCommon(), new PropertyEnum());
        $all = $propertyManager->getPropertyByClass(Php84PropertyHooksDto::class);
        $notSimple = $propertyManager->getPropertyAndNotSimpleType(Php84PropertyHooksDto::class);

        // 元数据保留供文档展示，但只读虚拟属性与无 setter 的 private(set)/protected(set) 不进入 notSimpleClass
        $this->assertArrayHasKey('computedChild', $all);
        $this->assertSame(Php84HookNestedChildDto::class, $all['computedChild']->className);
        $this->assertArrayNotHasKey('computedChild', $notSimple);
        $this->assertArrayNotHasKey('privateSetChild', $notSimple);
        $this->assertArrayNotHasKey('protectedSetChild', $notSimple);
        // 普通可写属性与带公开 setter 的 private(set) 属性正常进入嵌套校验
        $this->assertArrayHasKey('writableChild', $notSimple);
        $this->assertArrayHasKey('privateSetWithSetter', $notSimple);

        $validation = $this->makeDtoValidation($propertyManager);
        (new Required())->collectProperty(Php84HookNestedChildDto::class, 'title');

        // 不可写的 computedChild / privateSetChild / protectedSetChild 传入空数组不应触发 Required 校验失败
        $validation->validate(Php84PropertyHooksDto::class, [
            'computedChild' => [],
            'privateSetChild' => [],
            'protectedSetChild' => [],
            'writableChild' => ['title' => 'valid'],
            'privateSetWithSetter' => ['title' => 'valid'],
        ]);

        // 带公开 setter 的 privateSetWithSetter 仍正常触发嵌套 Required 校验
        $this->expectException(ValidationException::class);
        $validation->validate(Php84PropertyHooksDto::class, [
            'privateSetWithSetter' => [],
        ]);
    }

    public function testDtoCommonHookReflectionHelpers(): void
    {
        $this->requirePhp84Fixtures();

        $rc = new ReflectionClass(Php84PropertyHooksDto::class);

        $this->assertTrue(DtoCommon::isVirtualProperty($rc->getProperty('virtualWrite')));
        $this->assertTrue(DtoCommon::isWriteOnlyVirtualProperty($rc->getProperty('virtualWrite')));
        $this->assertFalse(DtoCommon::isReadOnlyVirtualProperty($rc->getProperty('virtualWrite')));
        $this->assertFalse(DtoCommon::hasGetHook($rc->getProperty('virtualWrite')));

        $this->assertTrue(DtoCommon::isVirtualProperty($rc->getProperty('full')));
        $this->assertTrue(DtoCommon::isReadOnlyVirtualProperty($rc->getProperty('full')));
        $this->assertFalse(DtoCommon::isWriteOnlyVirtualProperty($rc->getProperty('full')));
        $this->assertTrue(DtoCommon::hasGetHook($rc->getProperty('full')));

        $this->assertFalse(DtoCommon::isVirtualProperty($rc->getProperty('url')));
        $this->assertTrue(DtoCommon::hasGetHook($rc->getProperty('url')));
        $this->assertFalse(DtoCommon::isReadOnlyVirtualProperty($rc->getProperty('url')));
        $this->assertFalse(DtoCommon::isWriteOnlyVirtualProperty($rc->getProperty('url')));

        $this->assertTrue(DtoCommon::isAsymmetricNonPublicSet($rc->getProperty('privateSetCode')));
        $this->assertTrue(DtoCommon::isAsymmetricNonPublicSet($rc->getProperty('protectedSetCode')));
        $this->assertFalse(DtoCommon::isAsymmetricNonPublicSet($rc->getProperty('first')));
    }

    public function testDtoVisitorGeneratesIsInitializedGuardForBackedGetHook(): void
    {
        $code = <<<'PHP'
<?php

namespace AstDemo;

class HookGuardDemo
{
    public string $hooked;
    public string $plain;
}
PHP;
        $hookedInfo = new PropertyInfo();
        $hookedInfo->propertyName = 'hooked';
        $hookedInfo->jsonArrKey = 'hooked';
        $hookedInfo->hasGetHook = true;
        $hookedInfo->isVirtual = false;

        $plainInfo = new PropertyInfo();
        $plainInfo->propertyName = 'plain';
        $plainInfo->jsonArrKey = 'plain';

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);
        $visitor = new DtoVisitor('HookGuardDemo', ['hooked' => $hookedInfo, 'plain' => $plainInfo], true, 0);
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $ast = $traverser->traverse($ast);
        $output = (new Standard(['shortArraySyntax' => true]))->prettyPrintFile($ast);

        // backed get-hook 无默认值属性生成 readHookedProperty 安全读取（传入 $this 动态匹配声明类），普通属性保持轻量 ?? 表达式
        $this->assertStringContainsString(
            "\\Hyperf\\DTO\\DtoCommon::readHookedProperty(fn() => \$this->hooked, \$this, 'hooked', '')",
            $output
        );
        $this->assertStringContainsString("'plain' => \$this->plain ?? ''", $output);
        $this->assertStringNotContainsString('readHookedProperty(fn() => $this->plain', $output);
    }

    public function testReadHookedPropertyOnlyCatchesOwnUninitializedError(): void
    {
        $this->assertSame('ok', DtoCommon::readHookedProperty(static fn () => 'ok', 'App\Demo', 'x', 'fallback'));
        $this->assertSame('fallback', DtoCommon::readHookedProperty(static fn () => null, 'App\Demo', 'x', 'fallback'));
        $this->assertSame(
            'fallback',
            DtoCommon::readHookedProperty(
                static fn () => throw new Error('Typed property App\Demo::$x must not be accessed before initialization'),
                'App\Demo',
                'x',
                'fallback'
            )
        );

        // 其他属性、其他类同名属性（嵌套对象）、后缀同名类的未初始化 Error 以及其他业务 Error 均不得被吞掉
        foreach ([
            'Typed property App\Demo::$other must not be accessed before initialization',
            'Typed property App\Profile::$x must not be accessed before initialization',
            'Typed property Other\App\Demo::$x must not be accessed before initialization',
            'business error',
        ] as $message) {
            try {
                DtoCommon::readHookedProperty(
                    static fn () => throw new Error($message),
                    'App\Demo',
                    'x',
                    'fallback'
                );
                $this->fail('Expected Error to be rethrown: ' . $message);
            } catch (Error $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testReadHookedPropertyRethrowsNestedObjectUninitializedErrorAtRuntime(): void
    {
        $this->requirePhp84Fixtures();

        $suffix = bin2hex(random_bytes(4));
        $outer = 'HookOuter_' . $suffix;
        $inner = 'HookInner_' . $suffix;
        eval(<<<PHP
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            class {$inner} { public string \$name; }
            class {$outer} {
                public {$inner} \$profile;
                public string \$name { get => \$this->name . '/' . \$this->profile->name; }
                public function __construct() { \$this->profile = new {$inner}(); }
            }
            PHP);
        $outerFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $outer;
        $innerFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $inner;
        $object = new $outerFqcn();

        // 当前属性未初始化：回退默认值
        $this->assertSame('', DtoCommon::readHookedProperty(static fn () => $object->name, $outerFqcn, 'name', ''));

        // 当前属性已初始化、嵌套对象同名属性未初始化：必须原样抛出
        $object->name = 'n';
        try {
            DtoCommon::readHookedProperty(static fn () => $object->name, $outerFqcn, 'name', '');
            $this->fail('Expected nested uninitialized Error to be rethrown');
        } catch (Error $e) {
            $this->assertStringContainsString($innerFqcn . '::$name', $e->getMessage());
        }
    }

    public function testDtoVisitorTrustsReflectionForParentHookOverride(): void
    {
        if (PHP_VERSION_ID < 80400 || ! class_exists(PropertyHook::class)) {
            $this->markTestSkipped('PHP 8.4+ and nikic/php-parser ^5.6 are required for parent hook override test.');
        }

        $suffix = bin2hex(random_bytes(4));
        $base = 'HookBase_' . $suffix;
        $child = 'HookChild_' . $suffix;
        $code = <<<PHP
            <?php
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            class {$base} { public string \$name; }
            class {$child} extends {$base}
            {
                public string \$name {
                    get => strtoupper(parent::\$name::get());
                }
            }
            PHP;

        // 先加载原始类取反射：AST 中无 \$this->name，但反射判定为 backed
        eval(substr($code, 5));
        $childFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $child;
        $reflection = new ReflectionProperty($childFqcn, 'name');
        $this->assertFalse($reflection->isVirtual());

        $info = new PropertyInfo();
        $info->propertyName = 'name';
        $info->jsonArrKey = 'name';
        $info->isVirtual = DtoCommon::isVirtualProperty($reflection);
        $info->hasGetHook = DtoCommon::hasGetHook($reflection);

        $proxyChild = $child . '_Proxy';
        $proxyCode = str_replace("class {$child} ", "class {$proxyChild} ", $code);
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($proxyCode);
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new DtoVisitor($proxyChild, ['name' => $info], true, 0));
        $output = (new Standard(['shortArraySyntax' => true]))->prettyPrintFile($traverser->traverse($ast));

        $this->assertStringContainsString("readHookedProperty(fn() => \$this->name, \$this, 'name', '')", $output);

        // 去掉已定义的父类后加载代理子类，未初始化时安全回退、赋值后走 parent get hook
        $output = preg_replace('/^<\?php\s*/', '', $output);
        $output = preg_replace('/class ' . $base . '\s*\{[^}]*\}/', '', $output);
        eval($output);
        $proxyFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $proxyChild;
        $object = new $proxyFqcn();
        $this->assertSame(['name' => ''], $object->jsonSerialize());
        $object->name = 'alice';
        $this->assertSame(['name' => 'ALICE'], $object->jsonSerialize());
    }

    public function testDtoVisitorDistinguishesVirtualAndBackedHooksWithPhpParser5(): void
    {
        if (! class_exists(PropertyHook::class)) {
            $this->markTestSkipped('nikic/php-parser ^5.6 is required for PHP 8.4 property hooks AST tests.');
        }

        $code = <<<'PHP'
<?php

namespace AstDemo;

class RealHookDemo
{
    public string $backedGetSet {
        get => $this->backedGetSet;
        set => trim($value);
    }
    public string $backedShortSet {
        set => trim($value);
    }
    public \AstDemo\Address $backedObj {
        get => $this->backedObj;
        set => $this->backedObj = $value;
    }
    public string $virtualGet {
        get => 'computed';
    }
    public string $virtualSet {
        set {
            $this->backedGetSet = $value;
        }
    }
}
PHP;
        $props = [];
        foreach (['backedGetSet', 'backedShortSet', 'backedObj', 'virtualGet', 'virtualSet'] as $name) {
            $info = new PropertyInfo();
            $info->propertyName = $name;
            $info->jsonArrKey = $name;
            $props[$name] = $info;
        }

        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);
        $visitor = new DtoVisitor('RealHookDemo', $props, false, 2);
        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $ast = $traverser->traverse($ast);
        $output = (new Standard(['shortArraySyntax' => true]))->prettyPrintFile($ast);

        // backed 标量 hooked 属性在 level=2 下正常注入默认值
        $this->assertStringContainsString("public string \$backedGetSet = '' {", $output);
        $this->assertStringContainsString("public string \$backedShortSet = '' {", $output);
        // backed 非空类 hooked 属性不被改写为可空 ?Address
        $this->assertStringContainsString('public \AstDemo\Address $backedObj {', $output);
        // virtual hooked 属性禁止注入默认值
        $this->assertStringContainsString('public string $virtualGet {', $output);
        $this->assertStringContainsString('public string $virtualSet {', $output);
        $this->assertStringNotContainsString('$virtualGet =', $output);
        $this->assertStringNotContainsString('$virtualSet =', $output);
    }

    public function testDtoProxyClassGuardsInheritedAndTraitHookedProperties(): void
    {
        if (PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('PHP 8.4+ is required for inherited property hooks proxy test.');
        }

        require_once dirname(__DIR__) . '/Ast/Fixtures/Php84ProxyHooksDto.php';
        require_once dirname(__DIR__) . '/Ast/Fixtures/Php84HookedTrait.php';
        require_once dirname(__DIR__) . '/Ast/Fixtures/Php84InheritedHooksChildDto.php';

        (new Dto())->collectClass(Php84InheritedHooksChildDto::class);
        (new JSONField('own_field'))->collectProperty(Php84InheritedHooksChildDto::class, 'own');

        $proxyDir = $this->createTempDir();
        $config = m::mock(ConfigInterface::class);
        $config->shouldReceive('get')->withAnyArgs()->andReturn(null)->byDefault();
        $config->shouldReceive('get')->with('scan_cacheable', false)->andReturn(false)->byDefault();
        $config->shouldReceive('get')->with('dto', [])->andReturn([
            'proxy_dir' => $proxyDir . '/',
            'dto_default_value_level' => 0,
        ])->byDefault();
        $config->shouldReceive('get')->with('api_docs', [])->andReturn([])->byDefault();

        $proxyClass = new class(new DtoConfig($config)) extends DtoProxyClass {
            public function exposeGenProxyFile(): void
            {
                $this->genProxyFile();
            }
        };
        $proxyClass->exposeGenProxyFile();

        $proxyFile = $proxyDir . '/' . str_replace('\\', '_', Php84InheritedHooksChildDto::class) . '.dto.proxy.php';
        $this->assertFileExists($proxyFile);
        $proxyCode = (string) file_get_contents($proxyFile);

        // 继承自父类/trait 的 backed get-hook 统一传入 $this 在冷路径动态匹配声明类
        $this->assertStringContainsString("readHookedProperty(fn() => \$this->name, \$this, 'name', null)", $proxyCode);
        $this->assertStringContainsString("readHookedProperty(fn() => \$this->unionBacked, \$this, 'unionBacked', null)", $proxyCode);
        $this->assertStringContainsString("readHookedProperty(fn() => \$this->condGet, \$this, 'condGet', null)", $proxyCode);
        $this->assertStringContainsString("readHookedProperty(fn() => \$this->traitName, \$this, 'traitName', null)", $proxyCode);
        // 有默认值 / 虚拟 / 无 get hook 的继承属性及自身普通属性保持 ?? 轻量表达式
        $this->assertStringContainsString("'first' => \$this->first ?? null", $proxyCode);
        $this->assertStringContainsString("'full' => \$this->full ?? null", $proxyCode);
        $this->assertStringContainsString("'shortSet' => \$this->shortSet ?? null", $proxyCode);
        $this->assertStringContainsString("'own_field' => \$this->own ?? null", $proxyCode);
        $this->assertStringNotContainsString('$this->virtualWriteOnly', $proxyCode);

        $runtimeClass = 'Php84InheritedHooksRuntime_' . bin2hex(random_bytes(4));
        $evalCode = preg_replace('/^<\?php\s*/', '', $proxyCode);
        $evalCode = str_replace('class Php84InheritedHooksChildDto', 'class ' . $runtimeClass, $evalCode);
        eval($evalCode);
        $fqcn = 'HyperfTest\DTO\Ast\Fixtures\\' . $runtimeClass;

        // 未初始化时：父类/trait 的裸读型 backed get-hook 安全回退，控制流型保留原生返回值
        $decoded = json_decode((string) json_encode(new $fqcn(), JSON_THROW_ON_ERROR), true);
        $this->assertNull($decoded['name']);
        $this->assertNull($decoded['unionBacked']);
        $this->assertNull($decoded['traitName']);
        $this->assertSame('computed', $decoded['constGet']);
        $this->assertSame('inside-default', $decoded['coalesceGet']);
        $this->assertSame('fallback', $decoded['condGet']);
        $this->assertSame('init!', $decoded['full']);
        $this->assertSame('own', $decoded['own_field']);

        // 父类 condGet 在 flag=true 时读取未初始化底层存储：错误类名为父类，仍被精准捕获
        $flagTrue = new $fqcn();
        $flagTrue->flag = true;
        $this->assertNull(json_decode((string) json_encode($flagTrue, JSON_THROW_ON_ERROR), true)['condGet']);

        // 赋值后 set/get hook 正常生效
        $assigned = new $fqcn();
        $assigned->name = '  Bob  ';
        $assigned->traitName = '  Tr  ';
        $decodedAssigned = json_decode((string) json_encode($assigned, JSON_THROW_ON_ERROR), true);
        $this->assertSame('Bob', $decodedAssigned['name']);
        $this->assertSame('Tr', $decodedAssigned['traitName']);
    }

    public function testDtoProxyClassEndToEndJsonSerializeWithHooks(): void
    {
        if (PHP_VERSION_ID < 80400 || ! class_exists(PropertyHook::class)) {
            $this->markTestSkipped('PHP 8.4+ and nikic/php-parser ^5.6 are required for end-to-end proxy hooks test.');
        }

        require_once dirname(__DIR__) . '/Ast/Fixtures/Php84ProxyHooksDto.php';

        (new Dto())->collectClass(Php84ProxyHooksDto::class);
        (new JSONField('display_name'))->collectProperty(Php84ProxyHooksDto::class, 'name');
        (new JSONField('write_only_input'))->collectProperty(Php84ProxyHooksDto::class, 'virtualWriteOnly');

        $proxyDir = $this->createTempDir();
        $config = m::mock(ConfigInterface::class);
        $config->shouldReceive('get')->withAnyArgs()->andReturn(null)->byDefault();
        $config->shouldReceive('get')->with('scan_cacheable', false)->andReturn(false)->byDefault();
        $config->shouldReceive('get')->with('dto', [])->andReturn([
            'proxy_dir' => $proxyDir . '/',
            'dto_default_value_level' => 0,
        ])->byDefault();
        $config->shouldReceive('get')->with('api_docs', [])->andReturn([])->byDefault();

        $proxyClass = new class(new DtoConfig($config)) extends DtoProxyClass {
            public function exposeGenProxyFile(): void
            {
                $this->genProxyFile();
            }
        };
        $proxyClass->exposeGenProxyFile();

        $proxyFile = $proxyDir . '/' . str_replace('\\', '_', Php84ProxyHooksDto::class) . '.dto.proxy.php';
        $this->assertFileExists($proxyFile);
        $proxyCode = (string) file_get_contents($proxyFile);

        // 虚拟只写属性已排除出 jsonSerialize；无默认值的 backed get-hook 通过 readHookedProperty 安全读取。
        $this->assertStringNotContainsString("'write_only_input' =>", $proxyCode);
        $this->assertStringNotContainsString('$this->virtualWriteOnly', $proxyCode);
        $this->assertStringContainsString("'display_name' =>", $proxyCode);
        $this->assertStringContainsString("readHookedProperty(fn() => \$this->name, \$this, 'name', '')", $proxyCode);
        $this->assertStringContainsString("readHookedProperty(fn() => \$this->unionBacked, \$this, 'unionBacked', null)", $proxyCode);
        $this->assertStringNotContainsString('readHookedProperty(fn() => $this->first', $proxyCode);

        // 加载为独立类名实测 json_encode() 运行时行为
        $runtimeClass = 'Php84ProxyHooksRuntime_' . bin2hex(random_bytes(4));
        $evalCode = preg_replace('/^<\?php\s*/', '', $proxyCode);
        $evalCode = str_replace('class Php84ProxyHooksDto', 'class ' . $runtimeClass, $evalCode);
        eval($evalCode);
        $fqcn = 'HyperfTest\DTO\Ast\Fixtures\\' . $runtimeClass;

        // 1. 未初始化时：裸读型 backed get-hook（含联合类型）安全回退；
        //    控制流保护型（constGet / coalesceGet / issetGuardGet / condGet）完整保留 PHP 原生返回值
        $uninit = new $fqcn();
        $decodedUninit = json_decode((string) json_encode($uninit, JSON_THROW_ON_ERROR), true);
        $this->assertSame([
            'first' => 'init',
            'display_name' => '',
            'shortSet' => '',
            'unionBacked' => null,
            'constGet' => 'computed',
            'coalesceGet' => 'inside-default',
            'issetGuardGet' => 'from-isset',
            'flag' => false,
            'condGet' => 'fallback',
            'full' => 'init!',
        ], $decodedUninit);

        // 2. flag=true 时 condGet 会读取未初始化底层存储，此时精准捕获并回退默认空串
        $uninitFlagTrue = new $fqcn();
        $uninitFlagTrue->flag = true;
        $decodedFlagTrue = json_decode((string) json_encode($uninitFlagTrue, JSON_THROW_ON_ERROR), true);
        $this->assertSame('', $decodedFlagTrue['condGet']);

        // 3. 经映射赋值后序列化，set/get hook 与虚拟属性均输出正确结果
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;
        $mapped = $mapper->simpleMap([
            'display_name' => '  Alice  ',
            'shortSet' => '  Bob  ',
            'unionBacked' => 42,
            'constGet' => 'ignored-by-const-get',
            'coalesceGet' => '  Custom  ',
            'issetGuardGet' => 'explicit-val',
            'flag' => true,
            'condGet' => 'cond-val',
            'write_only_input' => 'ok',
        ], new $fqcn());
        $decodedMapped = json_decode((string) json_encode($mapped, JSON_THROW_ON_ERROR), true);
        $this->assertSame([
            'first' => 'written:ok',
            'display_name' => 'Alice',
            'shortSet' => 'Bob',
            'unionBacked' => '42',
            'constGet' => 'computed',
            'coalesceGet' => 'Custom',
            'issetGuardGet' => 'explicit-val',
            'flag' => true,
            'condGet' => 'cond-val',
            'full' => 'written:ok!',
        ], $decodedMapped);
    }

    public function testInheritedPrivateSetPropertyWritableWhenIgnoreVisibilityIsTrue(): void
    {
        $this->requirePhp84Fixtures();

        $suffix = bin2hex(random_bytes(4));
        $parent = 'InheritedPrivSetParent_' . $suffix;
        $child = 'InheritedPrivSetChild_' . $suffix;
        eval(<<<PHP
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            class {$parent} {
                public private(set) string \$pubPrivSet = 'init-pub';
                protected private(set) string \$protPrivSet = 'init-prot';
                public function readProt(): string { return \$this->protPrivSet; }
            }
            class {$child} extends {$parent} {}
            PHP);
        $childFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $child;

        // 默认 bIgnoreVisibility = false 时仍保护 private(set) 不被覆写
        $strictMapper = new JsonMapper();
        $strictMapper->bEnforceMapType = false;
        $strictDto = $strictMapper->simpleMap([
            'pubPrivSet' => 'blocked',
            'protPrivSet' => 'blocked',
        ], new $childFqcn());
        $this->assertSame('init-pub', $strictDto->pubPrivSet);
        $this->assertSame('init-prot', $strictDto->readProt());

        // 开启 bIgnoreVisibility = true 时使用声明类作用域的 ReflectionProperty 写入，不再抛 scope Error
        $ignoreMapper = new JsonMapper();
        $ignoreMapper->bEnforceMapType = false;
        $ignoreMapper->bIgnoreVisibility = true;
        $dto = $ignoreMapper->simpleMap([
            'pubPrivSet' => 'updated-pub',
            'protPrivSet' => 'updated-prot',
        ], new $childFqcn());
        $this->assertSame('updated-pub', $dto->pubPrivSet);
        $this->assertSame('updated-prot', $dto->readProt());
    }

    public function testChildOverridingOnlySetHookStillGetsReadHookedPropertyGuard(): void
    {
        if (PHP_VERSION_ID < 80400 || ! class_exists(PropertyHook::class)) {
            $this->markTestSkipped('PHP 8.4+ and nikic/php-parser ^5.6 are required for set-only hook override test.');
        }

        $suffix = bin2hex(random_bytes(4));
        $base = 'SetOverrideBase_' . $suffix;
        $child = 'SetOverrideChild_' . $suffix;
        $code = <<<PHP
            <?php
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            class {$base} {
                public string \$name { get => \$this->name; }
            }
            class {$child} extends {$base} {
                public string \$name { set => trim(\$value); }
            }
            PHP;
        eval(substr($code, 5));
        $childFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $child;
        $rp = new ReflectionProperty($childFqcn, 'name');

        $info = new PropertyInfo();
        $info->propertyName = 'name';
        $info->jsonArrKey = 'name';
        $info->isVirtual = DtoCommon::isVirtualProperty($rp);
        $info->hasGetHook = DtoCommon::hasGetHook($rp);

        $proxyChild = $child . '_Proxy';
        $proxyCode = str_replace("class {$child} ", "class {$proxyChild} ", $code);
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($proxyCode);
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new DtoVisitor($proxyChild, ['name' => $info], true, 0));
        $output = (new Standard(['shortArraySyntax' => true]))->prettyPrintFile($traverser->traverse($ast));

        $this->assertStringContainsString("readHookedProperty(fn() => \$this->name, \$this, 'name', '')", $output);

        $output = preg_replace('/^<\?php\s*/', '', $output);
        $output = preg_replace('/class ' . $base . '\s*\{.*?\}\s*(?=class )/s', '', $output);
        eval($output);
        $proxyFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $proxyChild;
        $obj = new $proxyFqcn();
        $this->assertSame(['name' => ''], $obj->jsonSerialize());
        $obj->name = '  alice  ';
        $this->assertSame(['name' => 'alice'], $obj->jsonSerialize());
    }

    public function testPromotedBackedGetHookWithDefaultsSurvivesWithoutConstructor(): void
    {
        if (PHP_VERSION_ID < 80400 || ! class_exists(PropertyHook::class)) {
            $this->markTestSkipped('PHP 8.4+ and nikic/php-parser ^5.6 are required for promoted hooks test.');
        }

        $suffix = bin2hex(random_bytes(4));
        $cls = 'PromotedHookDto_' . $suffix;
        $code = <<<PHP
            <?php
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            class {$cls} {
                public int \$id = 0;
                public function __construct(
                    int \$req,
                    public string \$withParamDefault = 'def' { get => \$this->withParamDefault; set => trim(\$value); },
                    public string \$injectedDefault { get => \$this->injectedDefault; set => trim(\$value); },
                ) {
                    \$this->id = \$req;
                }
            }
            PHP;
        $props = [];
        foreach (['id', 'withParamDefault', 'injectedDefault'] as $name) {
            $info = new PropertyInfo();
            $info->propertyName = $name;
            $info->jsonArrKey = $name;
            $props[$name] = $info;
        }
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($code);
        $traverser = new NodeTraverser();
        // level = 1 会给 injectedDefault 注入参数默认值 = ''，但跳过构造器时底层仍未初始化
        $traverser->addVisitor(new DtoVisitor($cls, $props, true, 1));
        $output = (new Standard(['shortArraySyntax' => true]))->prettyPrintFile($traverser->traverse($ast));

        $this->assertStringContainsString("readHookedProperty(fn() => \$this->withParamDefault, \$this, 'withParamDefault', '')", $output);
        $this->assertStringContainsString("readHookedProperty(fn() => \$this->injectedDefault, \$this, 'injectedDefault', '')", $output);

        eval(preg_replace('/^<\?php\s*/', '', $output));
        $fqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $cls;

        // 构造器含非 promoted 必填参数 $req，JsonMapper 走 newInstanceWithoutConstructor()，未传入的 promoted hook 字段不能崩溃
        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;
        $mapped = $mapper->simpleMap(['id' => 7], $fqcn);
        $this->assertSame([
            'id' => 7,
            'withParamDefault' => '',
            'injectedDefault' => '',
        ], $mapped->jsonSerialize());
    }

    public function testUnannotatedSubclassOverridingHookReusesParentProxyJsonSerialize(): void
    {
        if (PHP_VERSION_ID < 80400 || ! class_exists(PropertyHook::class)) {
            $this->markTestSkipped('PHP 8.4+ and nikic/php-parser ^5.6 are required for subclass reusing parent proxy test.');
        }

        $suffix = bin2hex(random_bytes(4));
        $parent = 'ProxyReuseParent_' . $suffix;
        $sub = 'ProxyReuseSub_' . $suffix;
        $parentCode = <<<PHP
            <?php
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            class {$parent} {
                public string \$name { get => \$this->name; set => trim(\$value); }
            }
            PHP;
        $info = new PropertyInfo();
        $info->propertyName = 'name';
        $info->jsonArrKey = 'name';
        $ast = (new ParserFactory())->createForNewestSupportedVersion()->parse($parentCode);
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new DtoVisitor($parent, ['name' => $info], true, 0));
        $parentProxy = (new Standard(['shortArraySyntax' => true]))->prettyPrintFile($traverser->traverse($ast));

        eval(preg_replace('/^<\?php\s*/', '', $parentProxy));
        eval(<<<PHP
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            class {$sub} extends {$parent} {
                public string \$name { get => strtoupper(parent::\$name::get()); }
            }
            PHP);

        $subFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $sub;
        $obj = new $subFqcn();
        // 未标 #[Dto] 的子类复用父类 jsonSerialize()，冷路径动态取声明类 $subFqcn 精确捕获未初始化 Error
        $this->assertSame(['name' => ''], $obj->jsonSerialize());
        $obj->name = '  hi  ';
        $this->assertSame(['name' => 'HI'], $obj->jsonSerialize());
    }

    public function testInputArraySkipsUninitializedBackedGetHookOnSourceObject(): void
    {
        $this->requirePhp84Fixtures();

        $suffix = bin2hex(random_bytes(4));
        $srcCls = 'HookSourceObj_' . $suffix;
        $dstCls = 'HookTargetObj_' . $suffix;
        eval(<<<PHP
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            class {$srcCls} {
                public string \$plainUninit;
                public string \$initialized = 'ok';
                public string \$uninitHook { get => \$this->uninitHook; set => trim(\$value); }
                public string \$constHook { get => 'from-hook'; set { \$this->constHook = \$value; } }
                public string \$writeOnly { set { \$this->initialized = \$value; } }
            }
            class {$dstCls} {
                public string \$initialized = '';
                public string \$uninitHook = 'keep-default';
                public string \$constHook = '';
            }
            PHP);

        $srcFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $srcCls;
        $dstFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $dstCls;

        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;
        $dst = $mapper->simpleMap(new $srcFqcn(), new $dstFqcn());

        $this->assertSame('ok', $dst->initialized);
        $this->assertSame('keep-default', $dst->uninitHook);
        $this->assertSame('from-hook', $dst->constHook);
    }

    public function testWidenedSetHookParameterTypesAreAcceptedWhilePreservingPrimaryMapping(): void
    {
        $this->requirePhp84Fixtures();

        $suffix = bin2hex(random_bytes(4));
        $itemCls = 'WidenedHookItem_' . $suffix;
        $dtoCls = 'WidenedHookDto_' . $suffix;
        eval(<<<PHP
            namespace HyperfTest\\DTO\\JsonMapper\\Runtime;
            use DateTimeImmutable;
            class {$itemCls} {
                public string \$city = '';
            }
            class {$dtoCls} {
                /** @var {$itemCls}[] */
                public array \$items = [] {
                    set(array|string \$value) => is_string(\$value)
                        ? array_map(static function (string \$c): {$itemCls} {
                            \$i = new {$itemCls}();
                            \$i->city = \$c;
                            return \$i;
                        }, explode(',', \$value))
                        : \$value;
                }
                public DateTimeImmutable \$createdAt {
                    set(DateTimeImmutable|string \$value) => is_string(\$value) ? new DateTimeImmutable(\$value) : \$value;
                }
                public string \$label = '' {
                    set(mixed \$value) => is_array(\$value) ? (string) json_encode(\$value) : (string) \$value;
                }
                public string \$nullableViaSet = 'init' {
                    set(?string \$value) => \$value ?? 'empty';
                }
            }
            PHP);

        $itemFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $itemCls;
        $dtoFqcn = 'HyperfTest\DTO\JsonMapper\Runtime\\' . $dtoCls;

        $mapper = new JsonMapper();
        $mapper->bEnforceMapType = false;
        // 1. 传入拓宽类型：字符串 -> items / createdAt，数组 -> label，null -> nullableViaSet（即使 bStrictNullTypes=true）
        $dto1 = $mapper->simpleMap([
            'items' => 'Chengdu,Beijing',
            'createdAt' => '2026-01-02',
            'label' => ['k' => 1],
            'nullableViaSet' => null,
        ], new $dtoFqcn());

        $this->assertCount(2, $dto1->items);
        $this->assertInstanceOf($itemFqcn, $dto1->items[0]);
        $this->assertSame('Chengdu', $dto1->items[0]->city);
        $this->assertSame('Beijing', $dto1->items[1]->city);
        $this->assertInstanceOf(\DateTimeImmutable::class, $dto1->createdAt);
        $this->assertSame('2026-01-02', $dto1->createdAt->format('Y-m-d'));
        $this->assertSame('{"k":1}', $dto1->label);
        $this->assertSame('empty', $dto1->nullableViaSet);

        // 2. 传入主类型数组时，仍保留 ItemDto[] 正常递归映射
        $dto2 = $mapper->simpleMap([
            'items' => [['city' => 'Shanghai']],
        ], new $dtoFqcn());
        $this->assertInstanceOf($itemFqcn, $dto2->items[0]);
        $this->assertSame('Shanghai', $dto2->items[0]->city);

        // 3. 传入既不匹配主类型也不在拓宽集合中的类型仍抛 MappingException
        $this->expectException(\Hyperf\DTO\Exception\MappingException::class);
        $mapper->simpleMap(['items' => 123], new $dtoFqcn());
    }

    public function testPublicReadonlyBehaviorIsConsistentAcrossPhpVersions(): void
    {
        $rc = new ReflectionClass(ReadonlyCrossVersionHolderDto::class);
        // PHP 8.4 中普通 public readonly 隐式带 protected(set)，isAsymmetricNonPublicSet 必须返回 false 与 8.1~8.3 一致
        $this->assertFalse(DtoCommon::isAsymmetricNonPublicSet($rc->getProperty('child')));

        $propertyManager = new PropertyManager(new DtoCommon(), new PropertyEnum());
        $all = $propertyManager->getPropertyByClass(ReadonlyCrossVersionHolderDto::class);
        $notSimple = $propertyManager->getPropertyAndNotSimpleType(ReadonlyCrossVersionHolderDto::class);

        $this->assertArrayHasKey('child', $all);
        $this->assertArrayNotHasKey('child', $notSimple);
        $this->assertArrayHasKey('writable', $notSimple);
    }

    private function requirePhp84Fixtures(): void
    {
        if (PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('PHP 8.4+ is required for property hooks and asymmetric visibility tests.');
        }
        require_once __DIR__ . '/Fixtures/Php84PropertyHooksFixtures.php';
    }

    private function makeDtoValidation(PropertyManager $propertyManager): DtoValidation
    {
        $translator = new Translator(new FakeTranslatorLoader(), 'en');
        $validatorFactory = new ValidatorFactory($translator);
        $container = new class($validatorFactory) implements ContainerInterface {
            public function __construct(private ValidatorFactoryInterface $validatorFactory)
            {
            }

            public function get(string $id)
            {
                return $id === ValidatorFactoryInterface::class ? $this->validatorFactory : null;
            }

            public function has(string $id): bool
            {
                return $id === ValidatorFactoryInterface::class || $id === StdoutLoggerInterface::class;
            }
        };
        ApplicationContext::setContainer($container);

        return new DtoValidation($propertyManager, new ValidationManager());
    }
}

class ReadonlyCrossVersionChildDto
{
    public string $title = '';
}

class ReadonlyCrossVersionHolderDto
{
    public readonly ReadonlyCrossVersionChildDto $child;

    public ReadonlyCrossVersionChildDto $writable;
}
