<?php

declare(strict_types=1);

namespace HyperfTest\DTO\JsonMapper\Fixtures;

use Hyperf\DTO\Annotation\Validation\Required;

class Php84HookNestedChildDto
{
    #[Required]
    public string $title = '';
}

class Php84PropertyHooksDto
{
    public string $first = 'init';

    public string $url = '' {
        get {
            return $this->url;
        }
        set {
            $this->url = trim($value);
        }
    }

    public string $virtualWrite {
        set {
            $this->first = 'from-virtual:' . $value;
        }
    }

    public string $full {
        get => $this->first . '!';
    }

    public Php84HookNestedChildDto $computedChild {
        get => new Php84HookNestedChildDto();
    }

    public Php84HookNestedChildDto $writableChild;

    private string $secretUrl = 'keep' {
        get {
            return $this->secretUrl;
        }
        set {
            $this->secretUrl = trim($value);
        }
    }

    public private(set) string $privateSetCode = 'init-priv';

    public protected(set) string $protectedSetCode = 'init-prot';

    public private(set) Php84HookNestedChildDto $privateSetChild;

    public protected(set) Php84HookNestedChildDto $protectedSetChild;

    public private(set) Php84HookNestedChildDto $privateSetWithSetter;

    public function setPrivateSetWithSetter(Php84HookNestedChildDto $child): void
    {
        $this->privateSetWithSetter = $child;
    }

    public function readSecretUrl(): string
    {
        return $this->secretUrl;
    }
}
