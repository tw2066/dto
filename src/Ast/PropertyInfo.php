<?php

declare(strict_types=1);

namespace Hyperf\DTO\Ast;

class PropertyInfo
{
    /**
     * 属性名称
     */
    public string $propertyName = '';

    /**
     * get方法名称
     */
    public string $getMethodName = '';

    /**
     * 别名 通过JSONField生成
     */
    public string $alias = '';

    /**
     * 生成json数组的key.
     */
    public string $jsonArrKey = '';

    /**
     * 是否生成json数组的key.
     */
    public bool $isJsonSerialize = true;

    /**
     * 是否为 PHP 8.4 虚拟属性（禁止默认值注入）.
     * 由 DtoProxyClass 依据反射赋值且具有最终决定权；null 表示未知，此时 DtoVisitor 才回退 AST 推断。
     */
    public ?bool $isVirtual = null;

    /**
     * 是否定义了 PHP 8.4 get hook（backed 未初始化属性不能直接用 ?? 兜底）.
     */
    public bool $hasGetHook = false;

    /**
     * 属性声明类（反射 getDeclaringClass），用于继承属性未初始化 Error 的精确匹配；null 表示未知（视为当前类）.
     */
    public ?string $declaringClass = null;

    /**
     * 属性是否带有默认值（反射 hasDefaultValue）；未在当前类 AST 中声明的继承属性据此判断是否需要守卫.
     */
    public bool $hasDefaultValue = false;
}
