<?php

declare(strict_types=1);

namespace HyperfTest\DTO\Ast\Fixtures;

use Hyperf\DTO\Annotation\Dto;
use Hyperf\DTO\Annotation\JSONField;

#[Dto]
class Php84ProxyHooksDto
{
    public string $first = 'init';

    #[JSONField('display_name')]
    public string $name {
        get => $this->name;
        set => trim($value);
    }

    public string $shortSet {
        set => trim($value);
    }

    public string $full {
        get => $this->first . '!';
    }

    #[JSONField('write_only_input')]
    public string $virtualWriteOnly {
        set {
            $this->first = 'written:' . $value;
        }
    }
}
