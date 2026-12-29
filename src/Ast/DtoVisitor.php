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
            }
            return null;
        }

        // 带可见性修饰符的构造器参数即 promoted 属性。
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
                $propertyFetch = new Expr\BinaryOp\Coalesce(
                    $propertyFetch,
                    $default
                );
                // backed 且无默认值的 get hook 属性在未初始化时执行 ?? 会触发 get hook 抛 Error，
                // 通过 ReflectionProperty::isInitialized() 先行守卫，普通属性零开销。
                if ($property->hasGetHook && ! $property->isVirtual
                    && array_key_exists($propertyName, $this->jsonSerializeNotDefaultValue)
                ) {
                    $isInitialized = new Expr\MethodCall(
                        new Expr\New_(
                            new Name\FullyQualified('ReflectionProperty'),
                            [
                                new Node\Arg(new Expr\Variable('this')),
                                new Node\Arg(new Node\Scalar\String_($propertyName)),
                            ]
                        ),
                        new Node\Identifier('isInitialized'),
                        [new Node\Arg(new Expr\Variable('this'))]
                    );
                    $propertyFetch = new Expr\Ternary($isInitialized, $propertyFetch, $default);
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
     * 仅在 php-parser 5.3+ 存在真实 hooks 节点时返回 true。
     */
    private function hasPropertyHooks(Node\Param|Node\Stmt\Property $node): bool
    {
        return property_exists($node, 'hooks') && is_array($node->hooks) && $node->hooks !== [];
    }

    /**
     * 判断属性是否为 PHP 8.4 虚拟属性：优先使用 DtoProxyClass 传入的反射元数据，
     * 直接调用 DtoVisitor 时则按 PHP 8.4 规则从 PropertyHook AST 检测是否引用 $this->propName。
     */
    private function isVirtualPropertyNode(Node\Param|Node\Stmt\Property $node, string $propName): bool
    {
        if (isset($this->propertyArr[$propName]) && $this->propertyArr[$propName]->isVirtual) {
            return true;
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
        $hasBackingAccess = $finder->findFirst($hooks, static function (Node $inner) use ($propName): bool {
            return $inner instanceof Expr\PropertyFetch
                && $inner->var instanceof Expr\Variable
                && $inner->var->name === 'this'
                && $inner->name instanceof Node\Identifier
                && $inner->name->toString() === $propName;
        }) !== null;
        return ! $hasBackingAccess;
    }
}
