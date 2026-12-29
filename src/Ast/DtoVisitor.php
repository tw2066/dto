<?php

declare(strict_types=1);

namespace Hyperf\DTO\Ast;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;

class DtoVisitor extends NodeVisitorAbstract
{
    public array $jsonSerializeNotDefaultValue = [];

    protected array $dataTypeDefaultValue = [
        'int' => 0,
        'float' => 0,
        'string' => '',
        'array' => [],
        'bool' => false,
        'mixed' => null,
    ];

    protected string $classShortName;

    /** @var Node\Stmt\Class_[] */
    private array $classStack = [];

    /** @var array<string, true> 最终无默认值且带 get hook 的 backed 属性（需安全读取兜底） */
    private array $propertiesNeedingInitGuard = [];

    /** @var array<string, true> 目标类自身 AST 中声明的属性（含 promoted），其余属性来自父类或 trait */
    private array $declaredPropertyNames = [];

    /**
     * @param PropertyInfo[] $propertyArr
     */
    public function __construct(
        protected string $classname,
        protected array $propertyArr,
        protected bool $isCreateJsonSerialize,
        protected int $dtoDefaultValueLevel,
    ) {
        $separator = strrpos($classname, '\\');
        $this->classShortName = $separator === false ? $classname : substr($classname, $separator + 1);
    }

    public function enterNode(Node $node)
    {
        if ($node instanceof Node\Stmt\Class_) {
            $this->classStack[] = $node;
        }
        return null;
    }

    public function leaveNode(Node $node)
    {
        if ($node instanceof Node\Stmt\Class_) {
            array_pop($this->classStack);
            return null;
        }

        $currentClass = end($this->classStack);
        if (! $currentClass instanceof Node\Stmt\Class_ || ! $this->isTargetClass($currentClass)) {
            return null;
        }

        if ($node instanceof Node\Stmt\Property) {
            $hasHooks = $this->hasPropertyHooks($node);
            foreach ($node->props as $prop) {
                $this->declaredPropertyNames[$prop->name->name] = true;
                if (! empty($prop->default)) {
                    continue;
                }
                $propName = $prop->name->name;
                $isVirtual = $this->isVirtualPropertyNode($node, $propName);
                $canInjectDefault = ! $node->isReadonly() && ! $isVirtual;
                // hooked 非空类类型不自动改写为可空 ?Class，避免破坏 hook 签名契约。
                $canRewriteToNullable = $canInjectDefault && ! $hasHooks;
                $default = $this->createDefaultValue($node, $propName, $canRewriteToNullable);
                // readonly 与虚拟 hooked 属性不能携带默认值；backed hooked 属性允许默认值注入。
                if ($this->dtoDefaultValueLevel > 0 && $canInjectDefault && $default !== null) {
                    $prop->default = $default;
                }
                if (empty($prop->default)) {
                    $this->recordInitGuardIfNeeded($node, $propName);
                }
            }
            return null;
        }

        // 带可见性修饰符的构造器参数即 promoted 属性。
        if ($node instanceof Node\Param && $node->flags !== 0 && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
            $this->declaredPropertyNames[$node->var->name] = true;
        }
        if ($node instanceof Node\Param && $node->flags !== 0 && $node->var instanceof Expr\Variable
            && is_string($node->var->name) && empty($node->default)) {
            $propName = $node->var->name;
            $hasHooks = $this->hasPropertyHooks($node);
            $isVirtual = $this->isVirtualPropertyNode($node, $propName);
            $canInjectDefault = ! $isVirtual;
            $canRewriteToNullable = $canInjectDefault && ! $hasHooks;
            $default = $this->createDefaultValue($node, $propName, $canRewriteToNullable);
            if ($this->dtoDefaultValueLevel > 0 && $canInjectDefault && $default !== null) {
                $node->default = $default;
            }
            if (empty($node->default)) {
                $this->recordInitGuardIfNeeded($node, $propName);
            }
        }
        return null;
    }

    public function afterTraverse(array $nodes)
    {
        foreach ($nodes as $namespace) {
            if (! $namespace instanceof Node\Stmt\Namespace_) {
                continue;
            }

            foreach ($namespace->stmts as $class) {
                if (! $class instanceof Node\Stmt\Class_ || ! $this->isTargetClass($class)) {
                    continue;
                }
                if ($this->isCreateJsonSerialize) {
                    $stmts = $this->createJsonSerialize();
                    if ($stmts) {
                        $class->stmts[] = $stmts;
                        $class->implements[] = new Name\FullyQualified('JsonSerializable');
                    }
                }
            }
        }

        return $nodes;
    }

    public function normalizeValue($value): Expr
    {
        if ($value instanceof Expr) {
            return $value;
        }

        if (is_null($value)) {
            return new Expr\ConstFetch(
                new Name('null')
            );
        }

        if (is_bool($value)) {
            return new Expr\ConstFetch(
                new Name($value ? 'true' : 'false')
            );
        }

        if (is_int($value)) {
            return new Node\Scalar\LNumber($value);
        }

        if (is_float($value)) {
            return new Node\Scalar\DNumber($value);
        }

        if (is_string($value)) {
            return new Node\Scalar\String_($value);
        }

        if (is_array($value)) {
            $items = [];
            $lastKey = -1;
            foreach ($value as $itemKey => $itemValue) {
                // for consecutive, numeric keys don't generate keys
                if ($lastKey !== null && ++$lastKey === $itemKey) {
                    $items[] = new Expr\ArrayItem(
                        self::normalizeValue($itemValue)
                    );
                } else {
                    $lastKey = null;
                    $items[] = new Expr\ArrayItem(
                        self::normalizeValue($itemValue),
                        self::normalizeValue($itemKey)
                    );
                }
            }

            return new Expr\Array_($items);
        }

        return new Expr\ConstFetch(
            new Name('null')
        );
    }

    protected function createJsonSerialize(): ?Node\Stmt\ClassMethod
    {
        $node = new Node\Stmt\ClassMethod('jsonSerialize', ['flags' => Node\Stmt\Class_::MODIFIER_PUBLIC]);
        $node->returnType = new Node\Identifier('array');
        $arrayItem = [];
        foreach ($this->propertyArr as $property) {
            $propertyName = $property->propertyName;
            $methodName = $property->getMethodName;
            $keyName = $property->jsonArrKey;

            if (! $property->isJsonSerialize) {
                continue;
            }

            if ($methodName) {
                // 方法
                $propertyFetch = new Expr\MethodCall(
                    new Expr\Variable('this'),
                    new Node\Identifier($methodName)
                );
            } else {
                // $this
                $propertyFetch = new Expr\PropertyFetch(
                    new Expr\Variable('this'),
                    new Node\Identifier($propertyName)
                );
                // 设置默认值
                $dataTypeKey = $this->jsonSerializeNotDefaultValue[$propertyName] ?? null;
                $value = $this->dataTypeDefaultValue[$dataTypeKey] ?? null;
                $default = $this->normalizeValue($value);
                // 无默认值的 backed get-hook 属性由运行时精准捕获当前属性未初始化 Error 并回退默认值，
                // 完整保留条件式/控制流 get hook 的原生返回值；普通属性保持 ?? 零开销。
                $guardClass = $this->resolveInitGuardClass($property);
                if ($guardClass !== null) {
                    $propertyFetch = new Expr\StaticCall(
                        new Name\FullyQualified('Hyperf\DTO\DtoCommon'),
                        new Node\Identifier('readHookedProperty'),
                        [
                            new Node\Arg(new Expr\ArrowFunction(['expr' => $propertyFetch])),
                            new Node\Arg($guardClass),
                            new Node\Arg(new Node\Scalar\String_($propertyName)),
                            new Node\Arg($default),
                        ]
                    );
                } else {
                    $propertyFetch = new Expr\BinaryOp\Coalesce(
                        $propertyFetch,
                        $default
                    );
                }
            }
            $key = new Node\Scalar\String_($keyName);
            $arrayItem[] = new Expr\ArrayItem($propertyFetch, $key);
        }
        if (empty($arrayItem)) {
            return null;
        }

        $node->stmts[] = new Node\Stmt\Return_(
            new Expr\Array_($arrayItem)
        );

        return $node;
    }

    private function createDefaultValue(Node\Param|Node\Stmt\Property $node, string $fieldName, bool $canInjectDefault): ?Expr
    {
        $type = $node->type;
        // 简单类型
        if ($type instanceof Node\Identifier && array_key_exists($dataTypeKey = $type->name, $this->dataTypeDefaultValue)) {
            $value = $this->dataTypeDefaultValue[$dataTypeKey];
            $this->dtoDefaultValueLevel == 0 && $this->jsonSerializeNotDefaultValue[$fieldName] = $dataTypeKey;
            return $this->normalizeValue($value);
        }
        if ($type instanceof Node\NullableType) {
            $this->dtoDefaultValueLevel == 0 && $this->jsonSerializeNotDefaultValue[$fieldName] = null;
            return new Expr\ConstFetch(new Name(['null']));
        }
        if ($type instanceof Name || $type instanceof Node\Identifier) {
            if ($this->dtoDefaultValueLevel == 2 && $canInjectDefault) {
                $node->type = new Node\NullableType($type);
                return new Expr\ConstFetch(new Name(['null']));
            }
            $this->jsonSerializeNotDefaultValue[$fieldName] = null;
        }
        return null;
    }

    private function isTargetClass(Node\Stmt\Class_ $class): bool
    {
        return $class->name?->toString() === $this->classShortName;
    }

    /**
     * 返回安全读取守卫使用的「属性声明类」表达式（用于精确匹配未初始化 Error），null 表示无需守卫：
     * - 目标类自身 AST 声明的属性：以 AST 分析结果为准（会考虑已注入的默认值），声明类为 self::class；
     * - 继承自父类或 trait 引入、未在当前类 AST 中重声明的属性：依据反射元数据，
     *   backed get-hook 且无默认值时守卫；父类属性的未初始化 Error 中类名为父类，trait 属性则为当前类。
     */
    private function resolveInitGuardClass(PropertyInfo $property): ?Expr
    {
        $propertyName = $property->propertyName;
        $selfClass = new Expr\ClassConstFetch(new Name('self'), new Node\Identifier('class'));
        if (isset($this->declaredPropertyNames[$propertyName])) {
            return isset($this->propertiesNeedingInitGuard[$propertyName]) ? $selfClass : null;
        }
        if (! $property->hasGetHook || $property->isVirtual !== false || $property->hasDefaultValue) {
            return null;
        }
        $declaringClass = $property->declaringClass === null ? null : ltrim($property->declaringClass, '\\');
        if ($declaringClass === null || $declaringClass === ltrim($this->classname, '\\')) {
            return $selfClass;
        }
        return new Expr\ClassConstFetch(new Name\FullyQualified($declaringClass), new Node\Identifier('class'));
    }

    /**
     * 仅在 php-parser 5.3+ 存在真实 hooks 节点时返回 true。
     */
    private function hasPropertyHooks(Node\Param|Node\Stmt\Property $node): bool
    {
        return property_exists($node, 'hooks') && is_array($node->hooks) && $node->hooks !== [];
    }

    /**
     * 判断属性是否为 PHP 8.4 虚拟属性：DtoProxyClass 传入的反射元数据具有最终决定权
     * （例如 parent::$prop::get() 覆盖父类属性时 AST 中无 $this->prop，但反射仍为 backed）；
     * 仅在反射信息未知（直接调用 DtoVisitor）时按 PHP 8.4 规则从 PropertyHook AST 检测是否引用 $this->propName。
     */
    private function isVirtualPropertyNode(Node\Param|Node\Stmt\Property $node, string $propName): bool
    {
        $reflectedVirtual = ($this->propertyArr[$propName] ?? null)?->isVirtual;
        if ($reflectedVirtual !== null) {
            return $reflectedVirtual;
        }
        if (! $this->hasPropertyHooks($node)) {
            return false;
        }
        $finder = new NodeFinder();
        /** @var array $hooks */
        $hooks = $node->hooks;
        foreach ($hooks as $hook) {
            // PHP 8.4 短箭头 set => expr 隐式写入底层存储，属于 backed 属性。
            if ($hook instanceof Node
                && property_exists($hook, 'name') && $hook->name instanceof Node\Identifier
                && property_exists($hook, 'body')
                && $hook->name->toLowerString() === 'set'
                && $hook->body instanceof Expr
            ) {
                return false;
            }
        }
        $hasBackingAccess = $finder->findFirst($hooks, fn (Node $inner): bool => $this->isBackingPropertyFetch($inner, $propName)) !== null;
        return ! $hasBackingAccess;
    }

    /**
     * 记录最终仍无默认值、且需要安全读取兜底的 backed get-hook 属性。
     */
    private function recordInitGuardIfNeeded(Node\Param|Node\Stmt\Property $node, string $propName): void
    {
        if ($this->hasPropertyHooks($node)) {
            /** @var array $hooks */
            $hooks = $node->hooks;
            if (! $this->isVirtualPropertyNode($node, $propName) && $this->hasGetHookNode($hooks)) {
                $this->propertiesNeedingInitGuard[$propName] = true;
            }
            return;
        }
        // 未携带 hooks AST（例如在 php-parser 4.x 下通过 PropertyInfo 直接构造 DtoVisitor）时回退反射元数据。
        $info = $this->propertyArr[$propName] ?? null;
        if ($info !== null && $info->hasGetHook && $info->isVirtual !== true) {
            $this->propertiesNeedingInitGuard[$propName] = true;
        }
    }

    private function hasGetHookNode(array $hooks): bool
    {
        foreach ($hooks as $hook) {
            if ($hook instanceof Node
                && property_exists($hook, 'name') && $hook->name instanceof Node\Identifier
                && $hook->name->toLowerString() === 'get'
            ) {
                return true;
            }
        }
        return false;
    }

    private function isBackingPropertyFetch(Node $node, string $propName): bool
    {
        return $node instanceof Expr\PropertyFetch
            && $node->var instanceof Expr\Variable
            && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier
            && $node->name->toString() === $propName;
    }
}
