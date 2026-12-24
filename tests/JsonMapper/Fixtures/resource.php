<?php

declare(strict_types=1);

namespace HyperfTest\DTO\JsonMapper\Fixtures;

/**
 * 用于验证 @var resource 在同命名空间存在同名 userland 类时的兼容解析。
 */
class resource
{
    public int $x = 0;
}
