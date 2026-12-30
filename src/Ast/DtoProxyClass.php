<?php

declare(strict_types=1);

namespace Hyperf\DTO\Ast;

use Hyperf\Di\Annotation\AnnotationCollector;
use Hyperf\Di\ReflectionManager;
use Hyperf\Di\ScanHandler\ScanHandlerInterface;
use Hyperf\DTO\Annotation\Dto;
use Hyperf\DTO\Annotation\JSONField;
use Hyperf\DTO\DtoCommon;
use Hyperf\DTO\DtoConfig;
use Hyperf\DTO\Exception\DtoException;
use Hyperf\Stringable\Str;
use Hyperf\Support\Composer;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter;
use SplFileInfo;
use Symfony\Component\Finder\Finder;

use function Hyperf\Support\make;

class DtoProxyClass
{
    private const MANIFEST_FILENAME = 'dto.proxy.map.json';

    protected ?array $classJSONFieldArr = null;

    protected ScanHandlerInterface $handler;

    public function __construct(protected DtoConfig $dtoConfig)
    {
        $this->getJSONFieldClass();
        $proxyDir = $this->dtoConfig->getProxyDir();
        if (file_exists($proxyDir) === false) {
            if (mkdir($proxyDir, 0755, true) === false) {
                throw new DtoException("Failed to create a directory : {$proxyDir}");
            }
        }
        $this->handler = $this->dtoConfig->getScanHandler();
    }

    public function getJSONFieldClass(): ?array
    {
        if ($this->classJSONFieldArr === null) {
            $arr = [];
            $classes = AnnotationCollector::getPropertiesByAnnotation(JSONField::class);
            foreach ($classes as $class) {
                $classname = $class['class'];
                $arr[$classname][$class['property']] = $class['annotation'];
            }
            $this->classJSONFieldArr = $arr;
        }
        return $this->classJSONFieldArr;
    }

    public function generic(): void
    {
        $scanned = $this->handler->scan();
        if ($scanned->isScanned()) {
            $classMap = $this->loadProxyClassMap();
            if ($classMap !== []) {
                $classLoader = Composer::getLoader();
                $classLoader->addClassMap($classMap);
                $classLoader->register(true);
            }
            return;
        }
        // 代理文件与清单齐全且开启扫描缓存时跳过(视为构建期产物); 否则走生成逻辑(内部按源文件 mtime 增量跳过)
        if (! $this->dtoConfig->isScanCacheable() || $this->hasMissingProxyFile()) {
            $this->genProxyFile();
        }

        exit;
    }

    /**
     * 加载代理类映射表：优先读取清单文件，避免反推类名损坏下划线或误加载孤儿代理；
     * 无清单文件时兼容旧构建产物，回退到目录扫描。
     *
     * @return array<string, string>
     */
    protected function loadProxyClassMap(): array
    {
        $proxyDir = $this->dtoConfig->getProxyDir();
        if (! is_dir($proxyDir)) {
            return [];
        }

        $manifestPath = $this->getManifestPath();
        if (is_file($manifestPath)) {
            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            if (is_array($decoded)) {
                $classMap = [];
                foreach ($decoded as $className => $filePath) {
                    if (is_string($className) && is_string($filePath) && is_file($filePath)) {
                        $classMap[$className] = $filePath;
                    }
                }
                return $classMap;
            }
        }

        $finder = new Finder();
        $finder->files()->name('*.dto.proxy.php')->in($proxyDir);

        $classMap = [];
        foreach ($finder->getIterator() as $value) {
            $classname = str_replace('_', '\\', $value->getBasename('.dto.proxy.php'));
            $classMap[$classname] = $value->getPathname();
        }
        return $classMap;
    }

    /**
     * 是否存在尚未生成的代理文件或缺失清单。
     */
    protected function hasMissingProxyFile(): bool
    {
        if (! is_file($this->getManifestPath())) {
            return true;
        }
        foreach ($this->getScanClass() as $class) {
            $rc = ReflectionManager::reflectClass($class);
            $files = new SplFileInfo($rc->getFileName());
            $proxyFile = $this->getProxyClassFilePath($class, $files->getRealPath());
            if (! is_file($proxyFile)) {
                return true;
            }
        }
        return false;
    }

    protected function genProxyFile(): void
    {
        $classes = $this->getScanClass();
        $classMap = [];

        foreach ($classes as $class) {
            /** @var ?Dto $dtoAnnotation */
            $dtoAnnotation = AnnotationCollector::getClassAnnotation($class, Dto::class);
            $rc = ReflectionManager::reflectClass($class);
            $files = new SplFileInfo($rc->getFileName());
            $proxyClassFilePath = $this->getProxyClassFilePath($class, $files->getRealPath());
            $classMap[$class] = $proxyClassFilePath;
            if (file_exists($proxyClassFilePath) && filemtime($proxyClassFilePath) >= $files->getMTime()) {
                continue;
            }
            $arr = [];
            $isCreateJsonSerialize = false;
            foreach ($rc->getProperties() as $property) {
                $propertyInfo = new PropertyInfo();
                $propertyName = $property->name;
                $propertyInfo->propertyName = $propertyName;
                $propertyInfo->isVirtual = DtoCommon::isVirtualProperty($property);
                $propertyInfo->hasGetHook = DtoCommon::hasGetHook($property);
                $propertyInfo->declaringClass = $property->getDeclaringClass()->getName();
                $propertyInfo->hasDefaultValue = $property->hasDefaultValue();

                $getMethodName = \Hyperf\Support\getter($property->name);
                if ($rc->hasMethod($getMethodName)) {
                    $propertyInfo->getMethodName = $getMethodName;
                }
                if (isset($this->classJSONFieldArr[$class][$propertyName])) {
                    /** @var JSONField $JSONField */
                    $JSONField = $this->classJSONFieldArr[$class][$propertyName];
                    if ($JSONField->name != $propertyName) {
                        $propertyInfo->alias = $JSONField->name;
                    }
                } elseif (! $property->isPublic()) {
                    $propertyInfo->isJsonSerialize = false;
                }
                if (! $propertyInfo->getMethodName && DtoCommon::isWriteOnlyVirtualProperty($property)) {
                    // PHP 8.4 虚拟只写属性（仅 set hook）无 getter 时不可读取，跳过 jsonSerialize 避免 write-only Error。
                    $propertyInfo->isJsonSerialize = false;
                }
                $propertyInfo->jsonArrKey = $propertyName;
                if ($convert = $this->dtoConfig->getResponsesGlobalConvert()) {
                    $isCreateJsonSerialize = true;
                    $propertyInfo->jsonArrKey = $convert->getValue($propertyName);
                }
                if ($convert = $dtoAnnotation?->responseConvert) {
                    $isCreateJsonSerialize = true;
                    $propertyInfo->jsonArrKey = $convert->getValue($propertyName);
                }
                if ($propertyInfo->alias) {
                    $isCreateJsonSerialize = true;
                    $propertyInfo->jsonArrKey = $propertyInfo->alias;
                }

                $arr[$propertyName] = $propertyInfo;
            }

            if ($rc->hasMethod('jsonSerialize')) {
                $isCreateJsonSerialize = false;
            }
            $content = $this->phpParser($class, $files->getRealPath(), $arr, $isCreateJsonSerialize);
            file_put_contents($proxyClassFilePath, $content);
        }

        file_put_contents(
            $this->getManifestPath(),
            (string) json_encode($classMap, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)
        );
    }

    protected function getScanClass(): array
    {
        $dtoClasses = AnnotationCollector::getClassesByAnnotation(Dto::class);
        $jsonFieldClass = $this->getJSONFieldClass() ?? [];

        return array_values(array_unique(array_merge(array_keys($dtoClasses), array_keys($jsonFieldClass))));
    }

    protected function getProxyClassFilePath($generateNamespaceClassName, $realPath): string
    {
        // 适配PhpAccessor组件
        if (Str::contains($realPath, '/@')) {
            $filename = $realPath;
        } else {
            $outputDir = $this->dtoConfig->getProxyDir();
            $generateClassName = str_replace('\\', '_', $generateNamespaceClassName);
            $filename = $outputDir . $generateClassName . '.dto.proxy.php';
        }
        return $filename;
    }

    protected function getManifestPath(): string
    {
        return $this->dtoConfig->getProxyDir() . self::MANIFEST_FILENAME;
    }

    protected function phpParser(string $classname, $filePath, $propertyArr, $isCreateJsonSerialize): string
    {
        $code = file_get_contents($filePath);
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        $ast = $parser->parse($code);

        $traverser = new NodeTraverser();
        $resVisitor = make(DtoVisitor::class, [$classname, $propertyArr, $isCreateJsonSerialize, $this->dtoConfig->getDtoDefaultValueLevel()]);
        $traverser->addVisitor($resVisitor);
        $ast = $traverser->traverse($ast);
        $prettyPrinter = new PrettyPrinter\Standard(['shortArraySyntax' => true]);
        return $prettyPrinter->prettyPrintFile($ast);
    }
}
