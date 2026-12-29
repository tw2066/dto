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
     */
    public bool $isVirtual = false;

    /**
     * 是否定义了 PHP 8.4 get hook（backed 未初始化属性不能直接用 ?? 兜底）.
     */
    public bool $hasGetHook = false;
}
