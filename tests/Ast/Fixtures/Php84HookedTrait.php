<?php

declare(strict_types=1);

namespace HyperfTest\DTO\Ast\Fixtures;

/**
 * trait 引入的 backed get-hook 属性：未初始化 Error 中的类名为使用 trait 的类。
 */
trait Php84HookedTrait
{
    public string $traitName {
        get => $this->traitName;
        set => trim($value);
    }
}
