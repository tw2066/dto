<?php

declare(strict_types=1);

namespace Hyperf\DTO;

use Error;
use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;

class DtoCommon extends JsonMapper
{
    /**
     * PHP 8.4 虚拟属性（未引用底层存储的 hooked 属性）无法拥有默认值。
     */
    public static function isVirtualProperty(ReflectionProperty $property): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }
        return $property->isVirtual();
    }

    /**
     * PHP 8.4 虚拟只读属性（仅定义 get hook、无 set hook）无法写入。
     */
    public static function isReadOnlyVirtualProperty(ReflectionProperty $property): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }
        return $property->isVirtual() && ! isset($property->getHooks()['set']);
    }

    /**
     * PHP 8.4 虚拟只写属性（仅定义 set hook、无 get hook）直接读取会抛出 write-only Error。
     */
    public static function isWriteOnlyVirtualProperty(ReflectionProperty $property): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }
        return $property->isVirtual() && ! isset($property->getHooks()['get']);
    }

    /**
     * PHP 8.4 属性是否定义了 get hook（未初始化的 backed get hook 使用 ?? 会触发未初始化 Error）。
     */
    public static function hasGetHook(ReflectionProperty $property): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }
        return isset($property->getHooks()['get']);
    }

    /**
     * PHP 8.4 非对称可见性（public private(set) / protected(set)），默认不允许外部写入。
     * PHP 8.4 中普通 public readonly 会隐式带有 protected(set)，此处排除 readonly 的隐式 protected(set)，
     * 保证与 PHP 8.1~8.3 语义一致（显式 public private(set) readonly 仍返回 true）。
     */
    public static function isAsymmetricNonPublicSet(ReflectionProperty $property): bool
    {
        if (PHP_VERSION_ID < 80400) {
            return false;
        }
        return $property->isPrivateSet() || ($property->isProtectedSet() && ! $property->isReadOnly());
    }

    /**
     * 安全读取无默认值的 PHP 8.4 backed get-hook 属性：
     * 完整保留用户 get hook 自身的计算/控制流返回值，仅在抛出「当前对象该属性声明类」的未初始化 Error 时回退默认值；
     * 其他类同名属性（如 get hook 内读取的嵌套对象）未初始化的 Error 原样抛出，避免掩盖业务缺陷。
     *
     * @param object|string $target 宿主对象实例（$this）或属性声明类名（向后兼容）
     */
    public static function readHookedProperty(callable $reader, object|string $target, string $propertyName, mixed $default): mixed
    {
        try {
            return $reader() ?? $default;
        } catch (Error $exception) {
            if (is_object($target)) {
                try {
                    $className = (new ReflectionProperty($target, $propertyName))->getDeclaringClass()->getName();
                } catch (ReflectionException) {
                    $className = $target::class;
                }
            } else {
                $className = ltrim($target, '\\');
            }
            $expected = 'Typed property ' . $className . '::$' . $propertyName . ' must not be accessed before initialization';
            if ($exception->getMessage() === $expected) {
                return $default;
            }
            throw $exception;
        }
    }

    /**
     * 获取PHP类型
     */
    public function getTypeName(ReflectionParameter|ReflectionProperty $rprop): string
    {
        if ($rprop->hasType()) {
            $rPropType = $rprop->getType();
            $propTypeName = $this->stringifyReflectionType($rPropType, $rprop->getDeclaringClass());
            if ($this->isSimpleType($propTypeName)) {
                return $propTypeName;
            }
            // 与 Hyperf AbstractCallableDefinitionCollector 一致：联合类型取第一个成员。
            // 首成员是内置类型时不要加前导反斜杠，交给 createPropertyFromType 按单类型处理。
            $parts = explode('|', $propTypeName);
            $first = $parts[0];
            if ($first === 'null' && isset($parts[1])) {
                $first = $parts[1];
            }
            if ($first === 'true' || $first === 'false') {
                return 'bool';
            }
            if ($this->isSimpleType($first)) {
                return $first;
            }
            return '\\' . ltrim($first, '\\');
        }
        return 'string';
    }

    public function isSimpleType(string $type): bool
    {
        return parent::isSimpleType($type);
    }

    public function getFullNamespace(?string $type, string $strNs): ?string
    {
        return parent::getFullNamespace($type, $strNs);
    }

    public function isArrayOfType(string $strType): bool
    {
        return parent::isArrayOfType($strType);
    }

    public function getSafeName(string $name): string
    {
        return parent::getSafeName($name);
    }

    /**
     * 复用映射器的属性访问器和类型判断，避免扫描阶段另维护一套规则
     *
     * @return array{bool, null|ReflectionMethod|ReflectionProperty, null|string, bool}
     */
    public function inspectPropertyMetadata(ReflectionClass $rc, string $name): array
    {
        return $this->inspectProperty($rc, $name);
    }

    public function removeNullable(?string $type): ?string
    {
        return parent::removeNullable($type);
    }
}
