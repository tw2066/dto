<?php

declare(strict_types=1);

namespace Hyperf\DTO;

use BackedEnum;
use BadMethodCallException;
use Error;
use Hyperf\Di\ReflectionManager;
use Hyperf\DTO\Annotation\ArrayType;
use Hyperf\DTO\Exception\DtoException;
use Hyperf\DTO\Exception\MappingException;
use Hyperf\DTO\Mapping\MappingContext;
use Hyperf\DTO\Scan\Property;
use Hyperf\DTO\Scan\PropertyEnum;
use Hyperf\DTO\Scan\PropertyManager;
use Hyperf\DTO\Type\PhpType;
use InvalidArgumentException;
use phpDocumentor\Reflection\DocBlock\Tags\Param;
use phpDocumentor\Reflection\DocBlock\Tags\Var_;
use phpDocumentor\Reflection\DocBlockFactory;
use phpDocumentor\Reflection\PseudoType;
use phpDocumentor\Reflection\PseudoTypes\ConstExpression;
use phpDocumentor\Reflection\PseudoTypes\FloatValue;
use phpDocumentor\Reflection\PseudoTypes\IntegerValue;
use phpDocumentor\Reflection\PseudoTypes\OffsetAccess;
use phpDocumentor\Reflection\PseudoTypes\StringValue;
use phpDocumentor\Reflection\Type;
use phpDocumentor\Reflection\Types\AbstractList;
use phpDocumentor\Reflection\Types\Array_;
use phpDocumentor\Reflection\Types\Callable_;
use phpDocumentor\Reflection\Types\Compound;
use phpDocumentor\Reflection\Types\Context;
use phpDocumentor\Reflection\Types\ContextFactory;
use phpDocumentor\Reflection\Types\Intersection;
use phpDocumentor\Reflection\Types\Mixed_;
use phpDocumentor\Reflection\Types\Never_;
use phpDocumentor\Reflection\Types\Null_;
use phpDocumentor\Reflection\Types\Nullable;
use phpDocumentor\Reflection\Types\Object_;
use phpDocumentor\Reflection\Types\Parent_;
use phpDocumentor\Reflection\Types\Resource_;
use phpDocumentor\Reflection\Types\Self_;
use phpDocumentor\Reflection\Types\Static_;
use phpDocumentor\Reflection\Types\This;
use phpDocumentor\Reflection\Types\Void_;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionObject;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Throwable;
use Traversable;
use TypeError;
use ValueError;

/**
 * DTO 输入映射内核。
 *
 * 普通 map 按类级字段计划直接读取输入并完成类型转换，不复制整棵输入树。
 * 实例缓存只保存类元数据；请求级预算保存在 MappingContext 中，避免协程间串扰。
 */
class JsonMapper
{
    /** 是否要求 simpleMap() 的首个输入必须为对象 */
    public bool $bEnforceMapType = true;

    /** 目标为类但输入为标量时是否拒绝隐式单参构造（BackedEnum 与 classFactories 除外） */
    public bool $bStrictObjectTypeChecking = true;

    /** 是否禁止将 null 写入非 nullable 属性 */
    public bool $bStrictNullTypes = true;

    /** 是否禁止数组元素中出现 null（元素类型非 nullable 时） */
    public bool $bStrictNullTypesInArrays = true;

    /** 是否允许直接写入 private/protected 属性或调用非 public setter */
    public bool $bIgnoreVisibility = false;

    /** @var array<string, callable|string> 接口/基类到具体类（或判别回调）的映射表 */
    public array $classMap = [];

    /** @var array<string, callable> 自定义实例化工厂表 */
    public array $classFactories = [];

    /** @var array<string, array> 反射方法与属性（含父类 private 属性），供 inspectProperty 复用 */
    private array $classMetadata = [];

    /** @var array<string, array> 每个 DTO 类的字段、候选键、访问器和类型计划，不含请求数据 */
    private array $mappingPlans = [];

    /** bIgnoreVisibility 改变时，已缓存的访问器计划必须整体重建 */
    private bool $mappingPlanVisibility = false;

    private ?PropertyManager $propertyManager = null;

    private ?DocBlockFactory $docBlockFactory = null;

    private ?ContextFactory $contextFactory = null;

    /** @var array<string, Context> 按属性声明类缓存命名空间上下文，避免重复读取源文件 */
    private array $docBlockContexts = [];

    /**
     * 禁止回退到上游通用映射，DTO 统一使用 simpleMap()。
     * @param mixed $json
     * @param mixed $object
     */
    public function map($json, $object)
    {
        throw new BadMethodCallException('JsonMapper::map() is disabled; use simpleMap().');
    }

    /**
     * DTO 专用映射入口：每次公开调用创建独立预算，嵌套对象共享该预算。
     * 支持对象/数组输入以及类名字符串目标。
     * @param mixed $data
     * @param mixed $object
     */
    public function simpleMap($data, $object, ?MappingContext $context = null)
    {
        if ($this->bEnforceMapType && ! is_object($data)) {
            throw new InvalidArgumentException(
                'JsonMapper::simpleMap() requires first argument to be an object'
                . ', ' . gettype($data) . ' given.'
            );
        }
        if (! is_object($object) && (! is_string($object) || ! class_exists($object))) {
            throw new InvalidArgumentException(
                'JsonMapper::simpleMap() requires second argument to '
                . 'be an object or existing class name'
                . ', ' . gettype($object) . ' given.'
            );
        }
        if (is_string($object)) {
            $object = $this->createInstance($object);
        }
        return $this->mapNode($data, $object, $context ?? new MappingContext(), 0);
    }

    /**
     * 数组元素映射：所有根元素共享一个 MappingContext，防止通过大批量数组
     * 绕过整棵树的累计键数限制；各元素仍走同一套类级计划。
     */
    public function mapArray(
        array|object $data,
        mixed $array,
        ?string $class = null,
        string $parent_key = ''
    ): mixed {
        return $this->mapArrayInternal(
            $data,
            $array,
            $class,
            $parent_key,
            new MappingContext(),
            0
        );
    }

    /**
     * @internal 验证阶段按 classMap 解析具体类；不调用 classFactories（工厂有副作用，且映射时会再次调用）
     *
     * @param bool $allowDynamic 文档生成等静态场景传 false：不执行 callable classMap（分派目标依赖运行时值），
     *                           标量转换目标（如 DateTime => 'string'）返回 null，由调用方降级为通用 object
     * @return ?string 应校验规则的类名；无 classMap 命中时类返回自身，接口返回 null（无具体规则可校验）
     */
    public function resolveMappedClass(?string $type, mixed $value, bool $allowDynamic = true): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }
        $type = ltrim($type, '\\');
        if ($this->classMap !== []) {
            if ($allowDynamic) {
                // getMappedType('\Foo') 同时匹配 classMap['\Foo'] 与 classMap['Foo']。
                $mapped = $this->getMappedType('\\' . $type, $value);
            } else {
                $target = $this->getClassMapTarget($type);
                if (is_callable($target)) {
                    // 文档期无法知道运行时分派结果，交给调用方输出通用 object。
                    return null;
                }
                $mapped = $target;
            }
            if (is_string($mapped) && $mapped !== '' && $mapped !== '\\' . $type) {
                $mapped = ltrim($mapped, '\\');
                if (! class_exists($mapped)) {
                    if (! $allowDynamic && $this->isSimpleType($mapped)) {
                        // 标量 classMap 目标（DateTime => 'string'）没有可生成的 schema。
                        return null;
                    }
                    throw new DtoException("classMap target [{$mapped}] for [{$type}] is not a loadable class");
                }
                return $mapped;
            }
        }
        // class_exists 对接口返回 false，接口自然落到 null。
        return class_exists($type) ? $type : null;
    }

    /**
     * @internal 返回仅有 setter、无同名声明属性的嵌套字段（dataKey => Property），供验证补充递归
     *
     * @return array<string, Property>
     */
    public function getSetterOnlyNestedProperties(string $className): array
    {
        $plan = $this->getMappingPlan($className);
        if ($plan['setterOnlyFields'] === []) {
            return [];
        }
        $result = [];
        foreach ($plan['fields'] as $field) {
            if (! isset($plan['setterOnlyFields'][$field['name']])) {
                continue;
            }
            $property = $field['property'];
            if ($property->isClassArray() || $property->className !== null || $property->interfaceName !== null) {
                $result[$field['primaryKey']] = $property;
            }
        }
        return $result;
    }

    public function getSetterName(string $name): string
    {
        return 'set' . $this->getCamelCaseName($this->getSafeName($name));
    }

    /**
     * 解析属性的类型注解，优先使用 ArrayType 注解，其次解析 @var 标签。
     * DocBlockFactory 在 Mapper 实例内复用，命名空间上下文按属性声明类缓存；继承属性
     * 不会因当前 DTO 所在命名空间不同而解析错类型。
     *
     * @param false|string $docblock 属性或构造方法的 docblock
     *
     * @return array Array of arrays.
     *               Key is the "@"-name like "param",
     *               each value is an array of the @-lines
     */
    public function parseAnnotationsNew(ReflectionClass $rc, ReflectionProperty $reflectionProperty, $docblock): array
    {
        $annotations = [];
        /** @var ReflectionAttribute $arrayType */
        $arrayType = $reflectionProperty->getAttributes(ArrayType::class)[0] ?? [];
        if (! empty($arrayType)) {
            $type = $arrayType->getArguments()[0] ?? $arrayType->getArguments()['value'] ?? null;
            if (! empty($type)) {
                if ($type instanceof PhpType) {
                    $type = $type->getValue();
                }
                $isSimpleType = $this->isSimpleType($type);
                if ($isSimpleType) {
                    $annotations['var'][] = $type . '[]';
                } else {
                    $annotations['var'][] = '\\' . trim($type, '\\') . '[]';
                }
                return $annotations;
            }
        }
        if (! is_string($docblock)) {
            return [];
        }
        $this->docBlockFactory ??= DocBlockFactory::createInstance();
        $declaringClass = $reflectionProperty->getDeclaringClass();
        $context = $this->getDocBlockContext($declaringClass);
        try {
            $block = $this->docBlockFactory->create($docblock, $context);
        } catch (Throwable $exception) {
            // 第三方类可能包含无法解析的 docblock；忽略该注解而不是阻断映射。
            return [];
        }
        foreach ($block->getTags() as $tag) {
            if ($tag instanceof Var_) {
                $normalized = $this->normalizeDocblockType($tag->getType(), $declaringClass, $rc);
                if ($normalized !== null) {
                    $annotations[$tag->getName()][] = $normalized;
                }
            } elseif ($tag instanceof Param) {
                // 构造器 @param 是提升属性与无 @var 属性的类型回退来源，
                // 保留变量名供 inspectProperty 按属性名匹配。
                $normalized = $this->normalizeDocblockType($tag->getType(), $declaringClass, $rc);
                $variableName = $tag->getVariableName();
                if ($normalized !== null && $variableName !== null) {
                    $annotations[$tag->getName()][] = $normalized . ' $' . $variableName;
                }
            }
        }
        return $annotations;
    }

    /**
     * 按 classMap 解析覆盖类型；键同时兼容带或不带前导反斜杠。
     */
    protected function getMappedType(?string $type, mixed $jvalue = null): ?string
    {
        if ($type === null || $type === '') {
            return $type;
        }
        $target = $this->classMap[$type] ?? null;
        if ($target === null) {
            $alternate = str_starts_with($type, '\\') ? substr($type, 1) : '\\' . $type;
            $target = $this->classMap[$alternate] ?? null;
        }
        if ($target === null || $target === '') {
            return $type;
        }
        return is_callable($target) ? $target($type, $jvalue) : $target;
    }

    /**
     * 按 classFactories 查找自定义工厂；键同时兼容带或不带前导反斜杠。
     */
    protected function getClassFactory(string $class): ?callable
    {
        if ($class === '') {
            return null;
        }
        if (isset($this->classFactories[$class])) {
            return $this->classFactories[$class];
        }
        $alternate = str_starts_with($class, '\\') ? substr($class, 1) : '\\' . $class;
        return $this->classFactories[$alternate] ?? null;
    }

    /**
     * 将短类名补全为当前命名空间下的完整类名；内置类型、伪类型及数组元素内置类型保持原样。
     */
    protected function getFullNamespace(?string $type, string $strNs): ?string
    {
        if ($type === null || $type === '' || $type[0] === '\\' || $strNs === '') {
            return $type;
        }
        $baseType = $type;
        while ($this->isArrayOfType($baseType)) {
            $baseType = substr($baseType, 0, -2);
        }
        if (PropertyEnum::isBuiltinType($baseType)) {
            // 仅这四个 phpdoc 别名可作为 userland 类短名；其他内置类型不触发自动加载。
            $hasNamespacedClass = in_array(strtolower($baseType), ['resource', 'integer', 'boolean', 'double'], true)
                && class_exists($strNs . '\\' . $baseType);
            if (! $hasNamespacedClass) {
                return $type;
            }
        }
        $prefix = explode('[', $type, 2)[0];
        if ($this->isSimpleType($prefix)) {
            return $type;
        }
        return '\\' . $strNs . '\\' . $type;
    }

    /**
     * 属性写入边界统一抛出 MappingException，避免联合类型和 variadic null 泄漏 TypeError。
     */
    protected function setProperty(object $object, ReflectionMethod|ReflectionProperty $accessor, mixed $value): void
    {
        try {
            if ($accessor instanceof ReflectionProperty) {
                $accessor->setValue($object, $value);
            } elseif (is_array($value) && $this->hasVariadicArrayType($accessor)) {
                $accessor->invoke($object, ...array_values($value));
            } else {
                $accessor->invoke($object, $value);
            }
        } catch (TypeError $exception) {
            throw new MappingException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * 内置类型不可实例化；非法 BackedEnum、接口和抽象类输入统一使用 MappingException。
     */
    protected function createInstance(string $class, bool $useParameter = false, mixed $jvalue = null): object
    {
        if (PropertyEnum::isBuiltinType($class)) {
            throw new MappingException("Cannot instantiate PHP built-in type [{$class}]");
        }
        $factory = $this->getClassFactory($class);
        try {
            if ($useParameter) {
                if ($factory !== null) {
                    return $factory($jvalue);
                }
                if (is_subclass_of($class, BackedEnum::class)) {
                    return $class::from($jvalue);
                }
                return new $class($jvalue);
            }
            if ($factory !== null) {
                return $factory();
            }
            $reflectClass = new ReflectionClass($class);
            $constructor = $reflectClass->getConstructor();
            if ($constructor === null || $constructor->getNumberOfRequiredParameters() > 0) {
                return $reflectClass->newInstanceWithoutConstructor();
            }
            return $reflectClass->newInstance();
        } catch (TypeError|ValueError $exception) {
            if (! $useParameter || ! is_subclass_of($class, BackedEnum::class)) {
                throw $exception;
            }
            throw new MappingException($exception->getMessage(), 0, $exception);
        } catch (Error $exception) {
            $isAbstract = class_exists($class) && (new ReflectionClass($class))->isAbstract();
            if (! interface_exists($class) && ! $isAbstract) {
                throw $exception;
            }
            throw new MappingException(
                "Cannot instantiate [{$class}] without a concrete class; configure classMap or classFactories",
                0,
                $exception
            );
        }
    }

    protected function getCamelCaseName(string $name): string
    {
        return str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $name)));
    }

    protected function getSafeName(string $name): string
    {
        return str_contains($name, '-') ? $this->getCamelCaseName($name) : $name;
    }

    protected function isSimpleType(string $type): bool
    {
        return in_array(
            $type,
            ['string', 'bool', 'boolean', 'int', 'integer', 'float', 'double', 'array', 'object', 'mixed'],
            true
        );
    }

    protected function isFlatType(string $type): bool
    {
        return in_array(
            $type,
            ['NULL', 'string', 'bool', 'boolean', 'int', 'integer', 'float', 'double'],
            true
        );
    }

    protected function isObjectOfSameType(string $type, mixed $value): bool
    {
        return is_object($value) && is_a($value, $type);
    }

    protected function isArrayOfType(string $strType): bool
    {
        return str_ends_with($strType, '[]');
    }

    protected function hasVariadicArrayType(ReflectionMethod|ReflectionProperty|null $accessor): bool
    {
        if (! $accessor instanceof ReflectionMethod) {
            return false;
        }
        $parameters = $accessor->getParameters();
        return count($parameters) === 1 && $parameters[0]->isVariadic();
    }

    protected function isNullable(?string $type): bool
    {
        if ($type === null || $type === '') {
            return false;
        }
        return stripos('|' . $type . '|', '|null|') !== false
            || str_contains('|' . $type, '|?');
    }

    protected function removeNullable(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $parts = [];
        foreach (explode('|', $type) as $part) {
            $cleaned = ltrim($part, '?');
            if (strcasecmp($cleaned, 'null') === 0) {
                continue;
            }
            $parts[] = $cleaned;
        }
        return implode('|', $parts);
    }

    protected function stringifyReflectionType(ReflectionType $type, ?ReflectionClass $declaringClass = null): string
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $type->getName();
            if (! $type->isBuiltin() && $declaringClass !== null) {
                if ($name === 'self') {
                    return '\\' . $declaringClass->getName();
                }
                if ($name === 'parent') {
                    $parent = $declaringClass->getParentClass();
                    if ($parent instanceof ReflectionClass) {
                        return '\\' . $parent->getName();
                    }
                }
            }
            return ($type->isBuiltin() ? '' : '\\') . $name;
        }
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            return implode('|', array_map(
                fn (ReflectionType $member): string => $this->stringifyReflectionType($member, $declaringClass),
                $type->getTypes()
            ));
        }
        return '';
    }

    /**
     * 解析 docblock 中的单行 @tag 注解，按标签名分组返回原始值列表。
     *
     * @return array<string, string[]>
     */
    protected static function parseAnnotations(string $docblock): array
    {
        if (strlen($docblock) < 5) {
            return [];
        }
        $body = substr($docblock, 3, -2);
        $annotations = [];
        if (preg_match_all('/@(?P<name>[A-Za-z_-]+)(?:[ \t]+(?P<value>[^\r\n]*?))?[ \t]*\r?$/m', $body, $matches)) {
            foreach ($matches['name'] as $index => $name) {
                $annotations[$name][] = $matches['value'][$index];
            }
        }
        return $annotations;
    }

    /**
     * @internal 按类缓存的唯一输入映射计划，测试可用子类统计构建次数。
     * visibility 属于访问器决策的一部分，运行中切换时必须使旧计划失效。
     */
    protected function getMappingPlan(string $className): array
    {
        $className = ltrim($className, '\\');
        if ($this->mappingPlanVisibility !== $this->bIgnoreVisibility) {
            $this->mappingPlans = [];
            $this->mappingPlanVisibility = $this->bIgnoreVisibility;
        }
        if (isset($this->mappingPlans[$className])) {
            return $this->mappingPlans[$className];
        }
        return $this->mappingPlans[$className] = $this->buildMappingPlan($className);
    }

    /**
     * 构建一次类级映射计划，热路径只读，不保存请求数据。
     *
     * 关键结构：
     * - fields：字段索引 => 主键、属性、访问器、类型、可空性和简单类型标记。
     * - namespace/className：嵌套类型解析和异常信息。
     *
     * 字段索引贯穿整个计划，避免输入解析与最终写入访问器错配。
     */
    protected function buildMappingPlan(string $className): array
    {
        $className = ltrim($className, '\\');
        $rc = ReflectionManager::reflectClass($className);
        [$methods, $reflectionProperties] = $this->getClassMetadata($rc);
        $methodsBySuffix = [];
        foreach ($methods as $method) {
            $methodName = $method->getName();
            if (! str_starts_with($methodName, 'set') || strlen($methodName) === 3
                || (! $method->isPublic() && ! $this->bIgnoreVisibility)
                || ! $this->isValidSetter($method)
            ) {
                continue;
            }
            $methodsBySuffix[strtolower(substr($methodName, 3))][] = $method;
        }

        $fields = [];
        $keyMap = [];
        $propertyManager = $this->getPropertyManager();
        $properties = $propertyManager->getPropertyByClass($className);
        $declaredFields = [];
        $normalizedDeclaredFields = [];
        foreach ($properties as $fieldName => $property) {
            $declaredFields[strtolower($fieldName)] = true;
            // user_name + setUserName：同一属性的两种命名形式，不能登记为 setter-only 字段。
            $normalizedDeclaredFields[strtolower(str_replace('_', '', $fieldName))] = true;
        }
        $setterOnlyFields = [];
        foreach ($methodsBySuffix as $methodsForField) {
            // 声明属性不重复登记；父类 private 的可写继承 setter 需要补充验证元数据。
            foreach ($methodsForField as $method) {
                $fieldName = $this->decapitalizeSetterSuffix(substr($method->getName(), 3));
                $hasDeclaredProperty = isset($declaredFields[strtolower($fieldName)])
                    || isset($normalizedDeclaredFields[strtolower(str_replace('_', '', $fieldName))]);
                if ($hasDeclaredProperty) {
                    $reflectionProperty = $reflectionProperties[$fieldName] ?? null;
                    $inheritedPrivate = $reflectionProperty !== null && $reflectionProperty->isPrivate()
                        && $reflectionProperty->getDeclaringClass()->getName() !== $className;
                    if (! $inheritedPrivate) {
                        continue;
                    }
                }
                [$hasProperty, $accessor, $type] = $this->inspectProperty($rc, $fieldName);
                if ($hasProperty && $accessor instanceof ReflectionMethod) {
                    $alias = $properties[$fieldName]->alias ?? null;
                    $properties[$fieldName] = $propertyManager->createPropertyFromType(
                        $type,
                        $rc->getNamespaceName(),
                        $alias
                    );
                    $setterOnlyFields[$fieldName] = true;
                    break;
                }
            }
        }
        foreach ($properties as $fieldName => $property) {
            $index = count($fields);
            [, $accessor, $type, $nullable] = $this->inspectProperty($rc, $fieldName);
            $type = $this->getFullNamespace($this->removeNullable($type), $rc->getNamespaceName());
            // 属性数组元数据优先；宽泛 setter 的嵌套类型回退到属性类声明。
            if ($property->arrClassName !== null) {
                $type = '\\' . $property->arrClassName . str_repeat('[]', max(1, $property->arrayDepth));
            } elseif ($property->arrInterfaceName !== null) {
                // 接口数组元素同样交给 createInstance 按 classMap/classFactories 解析。
                $type = '\\' . $property->arrInterfaceName . str_repeat('[]', max(1, $property->arrayDepth));
            } elseif ($property->arrSimpleType !== null) {
                $type = $property->arrSimpleType . str_repeat('[]', max(1, $property->arrayDepth));
            } elseif ($type === null || in_array($type, ['mixed', 'object', 'iterable'], true)) {
                // accessor 无法给出具体类型（wide/无类型 setter、联合类型）时，
                // 统一回退到属性声明推导出的单类型，保证映射与验证/文档一致。
                if ($property->className !== null || $property->interfaceName !== null) {
                    $type = '\\' . ($property->className ?? $property->interfaceName);
                } elseif ($property->enum !== null) {
                    $type = '\\' . $property->enum->className;
                } elseif ($property->typeDeclared
                    && $property->phpSimpleType !== null
                    && ! in_array($property->phpSimpleType, ['mixed', 'object'], true)) {
                    $type = $property->phpSimpleType;
                }
            }
            [$setHookExtraTypes, $setHookAllowsNull] = $this->resolveWidenedSetHookTypes($accessor);
            $fields[$index] = [
                'name' => $fieldName,
                'primaryKey' => $fieldName,
                'property' => $property,
                'accessor' => $accessor,
                'type' => $type,
                'nullable' => $nullable || $setHookAllowsNull,
                'simple' => $type !== null && $this->isSimpleType($type),
                'flat' => $type !== null && $this->isFlatType($type),
                'variadic' => $accessor !== null && $this->hasVariadicArrayType($accessor),
                'setHookExtraTypes' => $setHookExtraTypes,
            ];
            $this->registerDirectKey($keyMap, $fields, $fieldName, $index, $className);

            $alias = $property->alias;
            if ($alias !== null && $alias !== $fieldName) {
                if ($alias === '') {
                    throw new DtoException("JSONField alias cannot be empty for {$className}::{$fieldName}");
                }
                if (str_contains($alias, '.') || str_contains($alias, '*')) {
                    throw new DtoException(
                        "JSONField alias [{$alias}] for class {$className}::{$fieldName} must not contain '.' or '*'; "
                        . 'Laravel validation interprets them as nested paths'
                    );
                }
                // 只按 primaryKey 精确读取，连字符别名不再有 safe key 歧义。
                $fields[$index]['primaryKey'] = $alias;
                $this->registerDirectKey($keyMap, $fields, $alias, $index, $className);
            }
        }

        return [
            'fields' => $fields,
            'namespace' => $rc->getNamespaceName(),
            'className' => $className,
            'setterOnlyFields' => $setterOnlyFields,
        ];
    }

    /**
     * Try to find out if a property exists in a given class.
     * Checks property first, falls back to setter method.
     *
     * @param ReflectionClass $rc Reflection class to check
     * @param string $name Property name
     *
     * @return array First value: if the property exists
     *               Second value: the accessor to use (
     *               ReflectionMethod or ReflectionProperty, or null)
     *               Third value: type of the property
     *               Fourth value: if the property is nullable
     */
    protected function inspectProperty(ReflectionClass $rc, string $name): array
    {
        [$methods, $properties] = $this->getClassMetadata($rc);
        $rprop = $properties[$name] ?? null;
        $class = $rprop?->getDeclaringClass() ?? $rc;

        $setter = 'set' . $this->getCamelCaseName($name);
        $rmeth = $methods[strtolower($setter)] ?? null;

        if ($rmeth !== null) {
            // 任意大小写变体仍需精确命中；声明属性键可使用 setID 等缩写 setter。
            $isDeclaredPropertySetter = $rprop !== null && strcasecmp($rmeth->getName(), $setter) === 0;
            if (($rmeth->getName() === $setter || $isDeclaredPropertySetter)
                && ($rmeth->isPublic() || $this->bIgnoreVisibility)
                && $this->isValidSetter($rmeth)
            ) {
                $isNullable = false;
                $hasExplicitNullableType = false;
                $rparams = $rmeth->getParameters();
                if (count($rparams) > 0) {
                    $isNullable = $rparams[0]->allowsNull();
                    $ptype = $rparams[0]->getType();
                    if ($ptype !== null) {
                        $hasExplicitNullableType = $ptype->allowsNull();
                        $typeName = $this->stringifyReflectionType($ptype, $rmeth->getDeclaringClass());
                        if ($typeName === 'iterable') {
                            $typeName = 'array';
                        }
                        if ($typeName === 'true' || $typeName === 'false' || $typeName === 'null') {
                            return [true, $rmeth, null, $isNullable];
                        }
                        // allow overriding an "array" type hint
                        // with a more specific class in the docblock
                        if ($typeName !== 'array' && ! str_contains($typeName, '|')) {
                            return [
                                true, $rmeth,
                                $this->variadicElementType($rmeth, $typeName),
                                $isNullable,
                            ];
                        }
                    }
                }

                $type = $this->normalizeSetterDocblockType($rmeth, $rc);
                if ($type === null) {
                    return [true, $rmeth, null, $isNullable];
                }
                return [
                    true,
                    $rmeth,
                    $this->variadicElementType($rmeth, $type),
                    $hasExplicitNullableType || $this->isNullable($type),
                ];
            }
        }

        if ($rprop !== null) {
            if ($rprop->isStatic() || $rprop->isReadOnly() || DtoCommon::isReadOnlyVirtualProperty($rprop)) {
                return [true, null, null, false];
            }
            if ($this->isPropertyWritableByVisibility($rprop)) {
                $docblock = $rprop->getDocComment();
                if ($docblock === false && $class->hasMethod('__construct')) {
                    $docblock = $class->getMethod('__construct')->getDocComment();
                }
                // 修改：优先读取 ArrayType 注解，并使用 DocBlockFactory 解析命名空间
                $annotations = $this->parseAnnotationsNew($rc, $rprop, $docblock);

                if (! isset($annotations['var'][0])) {
                    if ($rprop->hasType() && isset($annotations['param'])) {
                        foreach ($annotations['param'] as $param) {
                            if (strpos($param . ' ', '$' . $rprop->getName() . ' ') !== false
                                || strpos($param . "\t", '$' . $rprop->getName() . "\t") !== false
                            ) {
                                [$type] = explode(' ', $param);
                                return [
                                    true, $rprop, $type, $this->isNullable($type),
                                ];
                            }
                        }
                    }

                    // If there is no annotations (higher priority) inspect
                    // if there's a scalar type being defined
                    if ($rprop->hasType()) {
                        $rPropType = $rprop->getType();
                        $propTypeName = $this->stringifyReflectionType($rPropType, $class);
                        if ($propTypeName === 'iterable') {
                            $propTypeName = 'array';
                        }
                        if ($this->isSimpleType($propTypeName)) {
                            return [
                                true,
                                $rprop,
                                $propTypeName,
                                $rPropType->allowsNull(),
                            ];
                        }
                        if ($propTypeName === 'true'
                            || $propTypeName === 'false'
                            || $propTypeName === 'null'
                            || str_contains($propTypeName, '|')
                        ) {
                            // 独立字面量/null 类型与联合类型按原值写入，交由 PHP 原生类型检查。
                            return [true, $rprop, null, $rPropType->allowsNull()];
                        }

                        return [
                            true,
                            $rprop,
                            '\\' . ltrim($propTypeName, '\\'),
                            $rPropType->allowsNull(),
                        ];
                    }

                    return [true, $rprop, null, false];
                }

                // support "@var type description"
                [$type] = explode(' ', $annotations['var'][0]);

                return [true, $rprop, $type, $this->isNullable($type)];
            }
            // no setter, private property
            return [true, null, null, false];
        }

        // no setter, no property
        return [false, null, null, false];
    }

    /**
     * 读取 classMap 原始目标（不执行 callable），键优先级与 getMappedType() 一致。
     */
    private function getClassMapTarget(string $type): mixed
    {
        return $this->classMap['\\' . $type] ?? $this->classMap[$type] ?? null;
    }

    /**
     * 映射单个 DTO 节点，只按字段主键读取输入。
     */
    private function mapNode(
        mixed $data,
        object $object,
        MappingContext $context,
        int $depth,
    ): object {
        $className = get_class($object);
        $plan = $this->getMappingPlan($className);
        $input = $this->inputArray($data, $className);
        $context->enterNode(count($input), $className, $depth);

        foreach ($plan['fields'] as $index => $field) {
            $primaryKey = $field['primaryKey'];
            if (! array_key_exists($primaryKey, $input)) {
                continue;
            }
            $this->writeField($object, $plan, $index, $input[$primaryKey], $context, $depth);
        }

        return $object;
    }

    /**
     * 转换并写入单个字段。
     * accessor 为 null 表示不可写（如 readonly、static 或无可见访问器），
     * 与未知字段区分处理。简单类型判断在计划中预计算；嵌套对象/数组继续
     * 使用当前请求的 MappingContext。
     */
    private function writeField(
        object $object,
        array $plan,
        int $index,
        mixed $jvalue,
        MappingContext $context,
        int $depth,
    ): void {
        $field = $plan['fields'][$index];
        $accessor = $field['accessor'];
        if ($accessor === null) {
            return;
        }
        $type = $field['type'];
        $propertyName = $field['name'];
        // primaryKey 才是请求体里的键；JSONField 别名与属性名不同时要同时展示两者。
        $key = $field['primaryKey'];
        $className = $plan['className'];

        if ($field['nullable'] || ! $this->bStrictNullTypes) {
            if ($jvalue === null) {
                $this->setProperty($object, $accessor, null);
                return;
            }
        } elseif ($jvalue === null) {
            throw new MappingException(
                $this->describeField($className, $propertyName, $key) . ' must not be NULL'
            );
        }

        if ($this->classMap !== []) {
            $type = $this->getMappedType($type, $jvalue);
        }
        if ($type === null || $type === 'mixed') {
            $this->setProperty($object, $accessor, $jvalue);
            return;
        }
        $hasClassConfig = $this->classMap !== [] || $this->classFactories !== [];
        $isSimple = $hasClassConfig ? $this->isSimpleType($type) : $field['simple'];
        $isFlat = $hasClassConfig ? $this->isFlatType($type) : $field['flat'];
        if (! $isSimple && $this->isObjectOfSameType($type, $jvalue)) {
            $this->setProperty($object, $accessor, $jvalue);
            return;
        }
        if ($field['setHookExtraTypes'] !== null
            && $this->matchesWidenedSetHookValue($field['setHookExtraTypes'], $type, $isSimple, $isFlat, $jvalue)
        ) {
            $this->setProperty($object, $accessor, $jvalue);
            return;
        }
        if ($isSimple && ! (is_array($jvalue) && $field['variadic'])) {
            // 数组不能隐式转成标量（避免 'Array' 字符串），数组类型也不接受标量输入。
            if (is_array($jvalue) && $type !== 'array') {
                throw new MappingException(
                    $this->describeField($className, $propertyName, $key)
                    . ' is of type array and cannot be converted to ' . $type
                );
            }
            if ($type === 'array' && ! is_array($jvalue) && ! is_object($jvalue)) {
                throw new MappingException(
                    $this->describeField($className, $propertyName, $key)
                    . ' must be an array, ' . gettype($jvalue) . ' given'
                );
            }
            if ($isFlat && ! $this->isFlatType(gettype($jvalue))) {
                throw new MappingException(
                    $this->describeField($className, $propertyName, $key)
                    . ' is of type ' . gettype($jvalue) . ' and cannot be converted to ' . $type
                );
            }
            settype($jvalue, $type);
            $this->setProperty($object, $accessor, $jvalue);
            return;
        }
        if ($type === '') {
            throw new MappingException('Empty type at property "' . $className . '::$' . $propertyName . '"');
        }
        if (strpos(str_replace('|null', '', $type), '|')) {
            throw new MappingException('Cannot decide which of the union types shall be used: ' . $type);
        }

        if ($field['variadic'] && ! is_array($jvalue) && $this->isFlatType(gettype($jvalue))) {
            // 上游 variadic setter 接受单个标量作为唯一实参。
            $jvalue = [$jvalue];
        }

        $array = null;
        $subtype = null;
        if ($this->isArrayOfType($type)) {
            $array = [];
            $subtype = substr($type, 0, -2);
        } elseif (substr($type, -1) === ']') {
            [$proptype, $subtype] = explode('[', substr($type, 0, -1));
            $array = $proptype === 'array' ? [] : $this->createInstance($proptype, false, $jvalue);
        } elseif (is_array($jvalue) && $this->hasVariadicArrayType($accessor)) {
            $array = [];
            $subtype = $type;
        } elseif (is_a($type, 'ArrayAccess', true) && is_a($type, 'Traversable', true)) {
            $array = $this->createInstance($type, false, $jvalue);
        }

        if ($array !== null) {
            if (! is_array($jvalue) && $this->isFlatType(gettype($jvalue))) {
                $elementType = $subtype === null || $subtype === '' ? '' : ' of ' . ltrim($subtype, '\\');
                throw new MappingException(
                    $this->describeField($className, $propertyName, $key) . ' must be an array' . $elementType
                    . ', ' . gettype($jvalue) . ' given'
                );
            }
            $subtypeNullable = $this->isNullable($subtype);
            $subtype = $this->getFullNamespace($this->removeNullable($subtype), $plan['namespace']);
            if ($subtypeNullable) {
                $subtype = '?' . $subtype;
            }
            $child = $this->mapArrayInternal(
                $jvalue,
                $array,
                $subtype,
                $key,
                $context,
                $depth
            );
        } elseif ($this->isFlatType(gettype($jvalue))) {
            if ($this->bStrictObjectTypeChecking
                && ! is_subclass_of($type, BackedEnum::class)
                && ! $this->getClassFactory($type)
            ) {
                throw new MappingException(
                    $this->describeField($className, $propertyName, $key) . ' must be an object of type ' . ltrim($type, '\\')
                    . ', ' . gettype($jvalue) . ' given'
                );
            }
            $child = $this->createInstance($type, true, $jvalue);
        } else {
            $child = $this->createInstance($type, false, $jvalue);
            $this->mapNode($jvalue, $child, $context, $depth + 1);
        }
        $this->setProperty($object, $accessor, $child);
    }

    /**
     * 构造字段异常前缀：JSONField 别名场景下同时给出请求键与 DTO 属性，
     * 避免只报 PHP 属性名导致在请求体中检索不到。
     */
    private function describeField(string $className, string $propertyName, string $primaryKey): string
    {
        if ($primaryKey === $propertyName) {
            return 'JSON property "' . $primaryKey . '" in class "' . $className . '"';
        }
        return 'JSON property "' . $primaryKey . '" (property "' . $className . '::$' . $propertyName . '")';
    }

    /**
     * 嵌套数组/ArrayObject 元素必须是数组或对象：递归形参带 array|object 类型，
     * 标量元素会直接抛 PHP TypeError，这里提前转成字段级映射异常。
     */
    private function assertArrayElement(mixed $jvalue, string $class, string $parentKey, int|string $key): void
    {
        if (is_array($jvalue) || is_object($jvalue)) {
            return;
        }
        throw new MappingException(
            'JSON property "' . ($parentKey !== '' ? $parentKey : '?') . '[' . $key . ']"'
            . ' is an array of type "' . $class . '" but contained a value of type "'
            . gettype($jvalue) . '"'
        );
    }

    /**
     * 处理数组元素的类型转换、null、class factory 和 ArrayObject 行为。
     * 与公共 map 分离是为了透传请求预算，避免嵌套数组重置上下文。
     */
    private function mapArrayInternal(
        array|object $data,
        mixed $array,
        ?string $class,
        string $parentKey,
        MappingContext $context,
        int $depth,
    ): mixed {
        $isNullable = $this->isNullable($class);
        $class = $this->removeNullable($class);
        $originalClass = $class;
        $hasClassMap = $this->classMap !== [];
        if (! $hasClassMap && ($originalClass === 'array' || $originalClass === 'object' || $originalClass === 'mixed')) {
            return $this->mapUntypedArrayElements($data, $array, $originalClass, $parentKey, $isNullable);
        }
        foreach ($data as $key => $jvalue) {
            if ($jvalue === null && $originalClass !== null && ! $isNullable && $this->bStrictNullTypesInArrays) {
                throw new MappingException(
                    'JSON property "' . ($parentKey !== '' ? $parentKey : '?') . '[' . $key . ']" must not be NULL'
                );
            }

            $class = $hasClassMap ? $this->getMappedType($originalClass, $jvalue) : $originalClass;
            if ($class === null) {
                $array[$key] = $jvalue;
            } elseif ($this->isArrayOfType($class)) {
                $this->assertArrayElement($jvalue, $class, $parentKey, $key);
                $childParentKey = ($parentKey !== '' ? $parentKey : '?') . '[' . $key . ']';
                $array[$key] = $this->mapArrayInternal(
                    $jvalue,
                    [],
                    substr($class, 0, -2),
                    $childParentKey,
                    $context,
                    $depth
                );
            } elseif ($this->isFlatType(gettype($jvalue))) {
                if ($jvalue === null) {
                    $array[$key] = null;
                } elseif ($this->isFlatType($class)) {
                    settype($jvalue, $class);
                    $array[$key] = $jvalue;
                } elseif ($class === 'mixed') {
                    $array[$key] = $jvalue;
                } elseif ($class === 'array' || $class === 'object') {
                    $this->assertArrayElement($jvalue, $class, $parentKey, $key);
                } elseif ($this->bStrictObjectTypeChecking
                    && ! is_subclass_of($class, BackedEnum::class)
                    && ! $this->getClassFactory($class)
                ) {
                    throw new MappingException(
                        'JSON property "' . ($parentKey !== '' ? $parentKey : '?') . '[' . $key . ']"'
                        . ' must be an object, ' . gettype($jvalue) . ' given'
                    );
                } else {
                    $array[$key] = $this->createInstance($class, true, $jvalue);
                }
            } elseif ($this->isFlatType($class)) {
                throw new MappingException(
                    'JSON property "' . ($parentKey !== '' ? $parentKey : '?') . '" is an array of type "'
                    . $class . '" but contained a value of type "' . gettype($jvalue) . '"'
                );
            } elseif ($hasClassMap && ($class === 'array' || $class === 'object' || $class === 'mixed')) {
                if ($class === 'array') {
                    $array[$key] = is_array($jvalue) ? $jvalue : (array) $jvalue;
                } elseif ($class === 'object') {
                    $array[$key] = is_object($jvalue) ? $jvalue : (object) $jvalue;
                } else {
                    $array[$key] = $jvalue;
                }
            } elseif (is_a($class, 'ArrayObject', true)) {
                $this->assertArrayElement($jvalue, $class, $parentKey, $key);
                $childParentKey = ($parentKey !== '' ? $parentKey : '?') . '[' . $key . ']';
                $array[$key] = $this->mapArrayInternal(
                    $jvalue,
                    $this->createInstance($class),
                    null,
                    $childParentKey,
                    $context,
                    $depth
                );
            } else {
                $child = $this->createInstance($class, false, $jvalue);
                $array[$key] = $this->mapNode(
                    $jvalue,
                    $child,
                    $context,
                    $depth + 1
                );
            }
        }
        return $array;
    }

    /**
     * array<array> / array<object> / array<mixed> 元素快速路径，避免污染标量与对象数组热循环。
     */
    private function mapUntypedArrayElements(
        array|object $data,
        mixed $array,
        string $elementType,
        string $parentKey,
        bool $isNullable,
    ): mixed {
        foreach ($data as $key => $jvalue) {
            if ($jvalue === null) {
                if ($elementType !== 'mixed' && ! $isNullable && $this->bStrictNullTypesInArrays) {
                    throw new MappingException(
                        'JSON property "' . ($parentKey !== '' ? $parentKey : '?') . '[' . $key . ']" must not be NULL'
                    );
                }
                $array[$key] = null;
                continue;
            }
            if ($elementType === 'mixed') {
                $array[$key] = $jvalue;
            } elseif ($elementType === 'array') {
                $this->assertArrayElement($jvalue, 'array', $parentKey, $key);
                $array[$key] = is_array($jvalue) ? $jvalue : (array) $jvalue;
            } elseif (is_object($jvalue)) {
                $array[$key] = $jvalue;
            } elseif (is_array($jvalue)) {
                $array[$key] = (object) $jvalue;
            } else {
                $this->assertArrayElement($jvalue, 'object', $parentKey, $key);
            }
        }
        return $array;
    }

    /**
     * 注册无需额外转换即可命中的唯一键；任何跨字段冲突都在构建计划时失败。
     */
    private function registerDirectKey(
        array &$keyMap,
        array $fields,
        string $key,
        int $index,
        string $className,
    ): void {
        if (isset($keyMap[$key]) && $keyMap[$key] !== $index) {
            $existingField = $fields[$keyMap[$key]]['name'];
            $fieldName = $fields[$index]['name'];
            throw new DtoException(
                "Input key [{$key}] for class {$className} is ambiguous between fields "
                . "[{$existingField}] and [{$fieldName}]; each field must have a unique property or alias key"
            );
        }
        $keyMap[$key] = $index;
    }

    /**
     * 将输入节点转为按键读取的数组。
     * Traversable 必须走迭代器，不能使用 get_object_vars()；普通对象则只读取
     * 当前作用域可见的 public 属性，与直接 foreach 对象的输入语义一致。
     */
    private function inputArray(mixed $data, string $className): array
    {
        if ($data === null) {
            return [];
        }
        if (is_array($data)) {
            return $data;
        }
        if ($data instanceof Traversable) {
            return iterator_to_array($data);
        }
        if (is_object($data)) {
            if (PHP_VERSION_ID < 80400) {
                return get_object_vars($data);
            }
            try {
                return get_object_vars($data);
            } catch (Error $exception) {
                if (! str_contains($exception->getMessage(), ' must not be accessed before initialization')) {
                    throw $exception;
                }
                return $this->extractReadableObjectVars($data);
            }
        }
        throw new DtoException("Class: {$className} - data must be object or array");
    }

    /**
     * PHP 8.4 冷路径回退：当源对象含未初始化 backed get-hook 属性导致 get_object_vars() 抛错时，
     * 逐个读取 public 非静态、非虚拟只写属性，仅跳过触发自身未初始化 Error 的属性，
     * 保持与普通未初始化属性被 get_object_vars() 静默跳过一致的语义。
     */
    private function extractReadableObjectVars(object $data): array
    {
        $result = [];
        $ro = new ReflectionObject($data);
        foreach ($ro->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || DtoCommon::isWriteOnlyVirtualProperty($property)) {
                continue;
            }
            $name = $property->getName();
            if (! DtoCommon::hasGetHook($property) && ! $property->isInitialized($data)) {
                continue;
            }
            try {
                $result[$name] = $property->getValue($data);
            } catch (Error $exception) {
                $declaringClass = $property->getDeclaringClass()->getName();
                $expected = 'Typed property ' . $declaringClass . '::$' . $name . ' must not be accessed before initialization';
                if ($exception->getMessage() === $expected) {
                    continue;
                }
                throw $exception;
            }
        }
        return $result;
    }

    /**
     * 提取 PHP 8.4 set hook 相对属性原生类型拓宽出的额外参数类型（例如 array 属性配 set(array|string $v)）。
     *
     * @return array{0: ?array<int, string>, 1: bool} [拓宽出的额外类型列表, set hook 是否允许 null]
     */
    private function resolveWidenedSetHookTypes(ReflectionMethod|ReflectionProperty|null $accessor): array
    {
        if (PHP_VERSION_ID < 80400 || ! $accessor instanceof ReflectionProperty) {
            return [null, false];
        }
        $setHook = $accessor->getHooks()['set'] ?? null;
        if ($setHook === null) {
            return [null, false];
        }
        $param = $setHook->getParameters()[0] ?? null;
        if ($param === null) {
            return [null, false];
        }
        $paramType = $param->getType();
        $propType = $accessor->getType();
        if ($paramType === null) {
            return $propType !== null ? [['mixed'], true] : [null, false];
        }
        $declaringClass = $accessor->getDeclaringClass();
        $paramMembers = $this->extractReflectionTypeMembers($paramType, $declaringClass);
        $propMembers = $propType !== null ? $this->extractReflectionTypeMembers($propType, $declaringClass) : [];
        $extra = array_values(array_diff($paramMembers, $propMembers));
        return [$extra === [] ? null : $extra, $param->allowsNull()];
    }

    /**
     * @return array<int, string>
     */
    private function extractReflectionTypeMembers(ReflectionType $type, ReflectionClass $declaringClass): array
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $this->stringifyReflectionType($type, $declaringClass);
            return $name === '' || $name === 'null' ? [] : [$name];
        }
        if ($type instanceof ReflectionUnionType) {
            $members = [];
            foreach ($type->getTypes() as $member) {
                foreach ($this->extractReflectionTypeMembers($member, $declaringClass) as $name) {
                    $members[] = $name;
                }
            }
            return array_values(array_unique($members));
        }
        return [];
    }

    /**
     * 判断输入值是否命中 set hook 拓宽出来的额外类型，若命中则放行交由 PHP 原生 set hook 转换。
     *
     * @param array<int, string> $extraTypes
     */
    private function matchesWidenedSetHookValue(
        array $extraTypes,
        string $primaryType,
        bool $isSimple,
        bool $isFlat,
        mixed $value,
    ): bool {
        foreach ($extraTypes as $extraType) {
            if ($extraType === 'mixed') {
                if ($this->isArrayOfType($primaryType) || $primaryType === 'array') {
                    if (! is_array($value) && ! is_object($value)) {
                        return true;
                    }
                } elseif ($isFlat) {
                    if (! $this->isFlatType(gettype($value))) {
                        return true;
                    }
                } elseif (! $isSimple && $this->isFlatType(gettype($value))) {
                    return true;
                }
                continue;
            }
            if ($extraType === 'string' && is_string($value)) {
                return true;
            }
            if ($extraType === 'int' && is_int($value)) {
                return true;
            }
            if ($extraType === 'float' && (is_float($value) || is_int($value))) {
                return true;
            }
            if ($extraType === 'bool' && is_bool($value)) {
                return true;
            }
            if ($extraType === 'true' && $value === true) {
                return true;
            }
            if ($extraType === 'false' && $value === false) {
                return true;
            }
            if ($extraType === 'array' && is_array($value)) {
                return true;
            }
            if ($extraType === 'iterable' && (is_array($value) || $value instanceof Traversable)) {
                return true;
            }
            if ($extraType === 'object' && is_object($value)) {
                return true;
            }
            if (str_starts_with($extraType, '\\') && is_object($value) && is_a($value, $extraType)) {
                return true;
            }
        }
        return false;
    }

    private function getPropertyManager(): PropertyManager
    {
        return $this->propertyManager ??= new PropertyManager(new DtoCommon(), new PropertyEnum());
    }

    /**
     * 判断属性是否允许按可见性写入（兼容 PHP 8.4 非对称可见性 private(set)/protected(set)）。
     */
    private function isPropertyWritableByVisibility(ReflectionProperty $property): bool
    {
        if ($this->bIgnoreVisibility) {
            return true;
        }
        if (! $property->isPublic()) {
            return false;
        }
        return ! DtoCommon::isAsymmetricNonPublicSet($property);
    }

    /**
     * 遵循 JavaBeans Introspector.decapitalize 规则推导 setter-only 字段名：
     * 前两个字符均为大写时保留原样（setURL → URL、setURLPath → URLPath），
     * 否则仅将首字母小写（setUserName → userName、setA → a）。
     */
    private function decapitalizeSetterSuffix(string $suffix): string
    {
        if (strlen($suffix) >= 2 && ctype_upper($suffix[0]) && ctype_upper($suffix[1])) {
            return $suffix;
        }
        return lcfirst($suffix);
    }

    /**
     * 只有非静态、且能接收 1 个实参的方法才可视为 DTO setter（允许可选参数、variadic 参数及带默认值的附加参数）。
     */
    private function isValidSetter(ReflectionMethod $method): bool
    {
        return ! $method->isStatic()
            && $method->getNumberOfParameters() >= 1
            && $method->getNumberOfRequiredParameters() <= 1;
    }

    /**
     * 区分上游容器语法（array[T]、\ArrayObject[T]）与 PHPStan 键访问语法（Child['id']、Foo[0]）。
     */
    private function isContainerOffsetAccess(OffsetAccess $type): bool
    {
        $offset = $type->getOffset();
        if ($offset instanceof StringValue
            || $offset instanceof IntegerValue
            || $offset instanceof FloatValue
            || $offset instanceof ConstExpression
        ) {
            return false;
        }
        $outer = $type->getType();
        if ($outer instanceof Array_) {
            return true;
        }
        if ($outer instanceof Object_ && $outer->getFqsen() !== null) {
            return is_a((string) $outer->getFqsen(), 'ArrayAccess', true);
        }
        return false;
    }

    /**
     * variadic setter（setChildren(Child ...$children)）接收元素列表，
     * 元数据按元素类型 + [] 表示，与普通类数组保持一致。
     */
    private function variadicElementType(ReflectionMethod $method, ?string $type): ?string
    {
        if ($type === null || $type === '' || ! $this->hasVariadicArrayType($method) || $this->isArrayOfType($type)) {
            return $type;
        }
        return $type . '[]';
    }

    /**
     * 缓存 inspectProperty 所需的反射信息。
     * 属性沿父链收集，确保父类 private 属性在 bIgnoreVisibility=true 时仍可
     * 按配置写入。
     */
    private function getClassMetadata(ReflectionClass $rc): array
    {
        $className = $rc->getName();
        if (isset($this->classMetadata[$className])) {
            return $this->classMetadata[$className];
        }

        $methods = [];
        foreach ($rc->getMethods() as $method) {
            $methods[strtolower($method->getName())] = $method;
        }

        $properties = [];
        $class = $rc;
        do {
            foreach ($class->getProperties() as $property) {
                $propName = $property->getName();
                if (! isset($properties[$propName])) {
                    // PHP 8.4 继承自父类的 private(set) 属性在子类 getProperties() 中绑定的是子类作用域，
                    // bIgnoreVisibility=true 时 setValue() 会报 scope Error，必须取声明类作用域的 ReflectionProperty。
                    if (PHP_VERSION_ID >= 80400
                        && $property->isPrivateSet()
                        && $property->getDeclaringClass()->getName() !== $class->getName()
                    ) {
                        $property = $property->getDeclaringClass()->getProperty($propName);
                    }
                    $properties[$propName] = $property;
                }
            }
        } while ($class = $class->getParentClass());

        $this->classMetadata[$className] = [$methods, $properties];
        return $this->classMetadata[$className];
    }

    /**
     * setter 的 @param 注解与属性 @var 共用同一套 DocBlock 类型归一化与命名空间解析规则。
     */
    private function normalizeSetterDocblockType(ReflectionMethod $method, ReflectionClass $targetClass): ?string
    {
        $docblock = $method->getDocComment();
        if (! is_string($docblock)) {
            return null;
        }
        $this->docBlockFactory ??= DocBlockFactory::createInstance();
        $declaringClass = $method->getDeclaringClass();
        try {
            $block = $this->docBlockFactory->create(
                $docblock,
                $this->getDocBlockContext($declaringClass)
            );
        } catch (Throwable) {
            return null;
        }
        $params = $method->getParameters();
        $firstParamName = $params !== [] ? $params[0]->getName() : null;
        $firstTag = null;
        foreach ($block->getTags() as $tag) {
            if (! $tag instanceof Param) {
                continue;
            }
            $firstTag ??= $tag;
            if ($firstParamName !== null && $tag->getVariableName() === $firstParamName) {
                return $this->normalizeDocblockType($tag->getType(), $declaringClass, $targetClass);
            }
        }
        if ($firstTag !== null) {
            return $this->normalizeDocblockType($firstTag->getType(), $declaringClass, $targetClass);
        }
        return null;
    }

    private function getDocBlockContext(ReflectionClass $class): Context
    {
        $className = $class->getName();
        if (! isset($this->docBlockContexts[$className])) {
            $this->contextFactory ??= new ContextFactory();
            $fileName = $class->getFileName();
            $source = $fileName === false ? '' : (string) @file_get_contents($fileName);
            $this->docBlockContexts[$className] = $this->contextFactory->createForNamespace(
                $class->getNamespaceName(),
                $source
            );
        }
        return $this->docBlockContexts[$className];
    }

    /**
     * 将 docblock 类型归一为 JsonMapper 可消费的字符串。
     * 支持 nullable、仅含一个非 null 类型的联合类型、list/array 泛型、
     * self/static/parent 与常见 PHPStan/Psalm 伪类型归约；
     * 多类型联合、交集、可空数组元素、不可映射内置类型和无法确定的泛型返回 null，
     * 由调用方回退到反射类型。
     */
    private function normalizeDocblockType(
        Type $type,
        ?ReflectionClass $declaringClass = null,
        ?ReflectionClass $targetClass = null,
    ): ?string {
        if ($type instanceof Nullable) {
            $normalized = $this->normalizeDocblockType($type->getActualType(), $declaringClass, $targetClass);
            return $normalized === null ? null : '?' . ltrim($normalized, '?');
        }
        if ($type instanceof Compound) {
            $nullable = false;
            $nonNullTypes = [];
            foreach ($type as $part) {
                if ($part instanceof Nullable) {
                    $nullable = true;
                    $part = $part->getActualType();
                }
                if ($part instanceof Null_) {
                    $nullable = true;
                    continue;
                }
                $nonNullTypes[] = $part;
            }
            if (count($nonNullTypes) !== 1) {
                return null;
            }
            $normalized = $this->normalizeDocblockType($nonNullTypes[0], $declaringClass, $targetClass);
            if ($normalized === null) {
                return null;
            }
            return $nullable ? '?' . ltrim($normalized, '?') : $normalized;
        }
        if ($type instanceof AbstractList) {
            $valueType = $type->getValueType();
            if ($valueType instanceof Mixed_) {
                return 'array';
            }
            $normalized = $this->normalizeDocblockType($valueType, $declaringClass, $targetClass);
            if ($normalized === null || str_starts_with($normalized, '?')) {
                return null;
            }
            return $normalized . '[]';
        }
        if ($type instanceof Self_) {
            return $declaringClass !== null ? '\\' . $declaringClass->getName() : null;
        }
        if ($type instanceof Static_ || $type instanceof This) {
            $resolved = $targetClass ?? $declaringClass;
            return $resolved !== null ? '\\' . $resolved->getName() : null;
        }
        if ($type instanceof Parent_) {
            $parent = $declaringClass?->getParentClass();
            return $parent instanceof ReflectionClass ? '\\' . $parent->getName() : null;
        }
        if ($type instanceof Resource_) {
            // resource 不是 PHP 保留字，同命名空间存在同名 userland 类时保留原样交由 getFullNamespace 解析。
            $namespace = $declaringClass?->getNamespaceName() ?? '';
            if ($namespace !== '' && class_exists($namespace . '\\resource')) {
                return 'resource';
            }
            return null;
        }
        if ($type instanceof Callable_
            || $type instanceof Intersection
            || $type instanceof Never_
            || $type instanceof Void_
        ) {
            return null;
        }
        if ($type instanceof OffsetAccess) {
            if (! $this->isContainerOffsetAccess($type)) {
                return null;
            }
            $normalized = (string) $type;
            return str_contains($normalized, '<') ? null : $normalized;
        }
        if ($type instanceof PseudoType) {
            $underlying = $type->underlyingType();
            if ($underlying !== $type) {
                return $this->normalizeDocblockType($underlying, $declaringClass, $targetClass);
            }
            return null;
        }

        $normalized = (string) $type;
        if (str_contains($normalized, '<')) {
            return null;
        }
        return $normalized;
    }
}
