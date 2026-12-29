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

    public string|int $unionBacked {
        get => $this->unionBacked;
        set => $this->unionBacked = $value;
    }

    public string $constGet {
        get => 'computed';
        set {
            $this->constGet = $value;
        }
    }

    public string $coalesceGet {
        get => $this->coalesceGet ?? 'inside-default';
        set => trim($value);
    }

    public string $issetGuardGet {
        get => isset($this->issetGuardGet) ? $this->issetGuardGet : 'from-isset';
        set => $this->issetGuardGet = $value;
    }

    public bool $flag = false;

    public string $condGet {
        get => $this->flag ? $this->condGet : 'fallback';
        set => $this->condGet = $value;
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
