<?php

declare(strict_types=1);

namespace HyperfTest\DTO\Ast\Fixtures;

use Hyperf\DTO\Annotation\Dto;

/**
 * 子类未重声明父类 / trait 的 hooked 属性：本文件自身不含 hooks 语法，php-parser 4.x 亦可解析。
 */
#[Dto]
class Php84InheritedHooksChildDto extends Php84ProxyHooksDto
{
    use Php84HookedTrait;

    public string $own = 'own';
}
