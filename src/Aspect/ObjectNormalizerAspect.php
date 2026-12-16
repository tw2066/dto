<?php

declare(strict_types=1);

namespace Hyperf\DTO\Aspect;

use Hyperf\Di\Aop\ProceedingJoinPoint;
use Hyperf\Di\ReflectionManager;
use Hyperf\DTO\Mapper;

use function Hyperf\Support\make;

class ObjectNormalizerAspect
{
    public array $classes = [
        'Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer::denormalize',
    ];

    /** @var array<string, bool> 按类型缓存是否适合无参实例化并交给 Mapper::map */
    private array $mappableCache = [];

    /**
     * @return mixed
     */
    public function process(ProceedingJoinPoint $proceedingJoinPoint)
    {
        $data = $proceedingJoinPoint->arguments['keys']['data'];
        $type = $proceedingJoinPoint->arguments['keys']['type'];
        if (! $this->canMap($data, $type)) {
            return $proceedingJoinPoint->process();
        }
        return Mapper::map($data, make($type));
    }

    private function canMap(mixed $data, mixed $type): bool
    {
        if (! is_array($data) && ! is_object($data)) {
            return false;
        }
        if (! is_string($type) || $type === '') {
            return false;
        }
        // 已是目标类型实例时交回 Symfony 原样返回，避免重复实例化丢失 private/protected/readonly 属性。
        if (is_object($data) && $data instanceof $type) {
            return false;
        }
        if (isset($this->mappableCache[$type])) {
            return $this->mappableCache[$type];
        }
        if (! class_exists($type)) {
            return $this->mappableCache[$type] = false;
        }
        $rc = ReflectionManager::reflectClass($type);
        if (! $rc->isInstantiable() || $rc->isEnum()) {
            return $this->mappableCache[$type] = false;
        }
        $constructor = $rc->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            return $this->mappableCache[$type] = false;
        }
        return $this->mappableCache[$type] = true;
    }
}
