# DTO 4.0 升级说明

## 核心变化

4.0 将输入别名、setter、类型转换和冲突处理统一到 JsonMapper 的类级映射计划：

- DTO 专用入口为 `JsonMapper::simpleMap()`；`Mapper::map()` / `mapArray()` 作为组件门面，按 DTO 字段直接读取输入并映射，不创建整棵 canonical 输入副本。
- 原 `JsonMapper::map()` 不再回退到上游通用映射，调用会抛出 `BadMethodCallException` 并提示使用 `simpleMap()`。
- HTTP `#[Valid]` 请求直接按外部 primaryKey 验证原始输入，验证后由字段映射计划完成 DTO 映射。
- RPC 输入统一走 Symfony `NormalizerInterface::denormalize`，含嵌套 DTO 与 BackedEnum；`ObjectNormalizerAspect` 拦截 Symfony 的 `denormalize` 用于响应序列化。验证直接读取原始数组，非 DTO 参数保持原 denormalize 流程。
- `JSONField` 只保存外部别名与 PHP 属性的映射，继续支持输入别名和响应输出别名。
- 代理只负责响应序列化，不再生成 `_set_dto_alias_*` 输入 setter。

`MappingContext` 和映射计划均为内部实现，不是新的业务编程模型。现有 `Mapper::map()`、`mapArray()`、`copyProperties()` 和普通 PHP DTO 用法不变。

## 必须检查的 breaking change

### 1. 验证规则使用外部 primaryKey

验证规则、messages、attributes 的默认键使用与请求一致的外部 primaryKey。`Same`、`RequiredIf` 等跨字段参数以及 `customKey` 也应引用外部 primaryKey 路径。验证输入仅接受数组，不再自动转换 object 或 `Traversable`；RPC 输入统一走 Symfony denormalize。

```php
#[JSONField('user_name')]
#[Required]
public string $userName;
```

规则键和客户端收到的验证错误键均为 `user_name`；验证器直接读取原始输入，不再经过 canonical 数据转换。`isValidationCustomAttributes=true` 时，现有自定义 attribute 名称继续优先。

### 2. 输入只接受字段主键

普通映射、验证和 RPC 输入只接受字段的 `primaryKey`：存在 `JSONField` 时使用显式别名，否则使用 PHP 属性名。

- 不再接受别名与 PHP 属性名互换输入。
- 不再接受隐式 snake_case、kebab-case、setter 或大小写变体。
- 同时提供主键和其他键时只读取主键；非主键直接忽略，不记录日志，也不再提供异常或 handler 兼容策略。

### 3. 输入别名不再提供隐藏写入通道

主键输入遵循统一访问策略：优先合法业务 setter，其次按现有可见性和 `bIgnoreVisibility` 写属性；static、readonly 和没有可写访问器的 private/protected 属性不会通过旧别名 setter 特殊写入。

若旧代码依赖该行为，请添加正常业务 setter，或显式使用已有的可见性配置。

### 4. 删除内部别名方法约定

`_set_dto_alias_*`、`DtoConfig::getDtoAliasMethodName()`、`isDtoAliasMethodName()` 及 AST 输入 setter 生成已删除。响应 `jsonSerialize()`、输出别名、response convert、默认值和已有自定义序列化不受影响。

### 5. 必须重建代理

升级到 4.0 后，建议清理并重新生成 `runtime/container/proxy/` 中的 DTO 代理。代理缓存只检查文件是否存在及源文件 mtime，不再检查生成器版本标记，因此旧代理不会仅因版本不同而自动失效。

### 6. 移除 `netresearch/jsonmapper` 依赖与异常变更

`tangwei/dto` 不再依赖 `netresearch/jsonmapper`，`Hyperf\DTO\JsonMapper` 改为独立实现（不再继承全局 `\JsonMapper`）：

- **映射异常统一迁移**：原 `JsonMapper_Exception` 全部替换为 `Hyperf\DTO\Exception\MappingException`（继承自 `Hyperf\DTO\Exception\DtoException`）。业务代码或全局异常处理器中如有 `catch (\JsonMapper_Exception)`，需改为 `catch (MappingException)` 或 `catch (DtoException)`。
- **不再满足 `\JsonMapper` 类型约束**：若业务代码存在 `\JsonMapper` 参数类型声明或 `$mapper instanceof \JsonMapper` 判断，请改为 `Hyperf\DTO\JsonMapper`。
- **移除已失效的上游属性与方法**：`bExceptionOnUndefinedProperty`、`bExceptionOnMissingData`、`bRemoveUndefinedAttributes`、`undefinedPropertyHandler`、`postMappingMethod`、`postMappingMethodArguments` 及 `setLogger()` 已彻底移除，需清理旧代码中的残留调用或赋值。
- **独立使用上游包的业务需显式声明依赖**：若业务代码直接 `new \JsonMapper()` 且此前仅依赖传递安装，请在项目自身的 `composer.json` 中显式引入 `netresearch/jsonmapper`。

## 保留的行为

- PHP >= 8.1 和 Hyperf 3.1/3.2 的依赖约束不变；已移除 `netresearch/jsonmapper` 依赖，映射引擎由 `Hyperf\DTO\JsonMapper` 独立实现。
- `Hyperf\DTO\JsonMapper` 的 `bEnforceMapType`、`bStrictObjectTypeChecking`、`bStrictNullTypes`、`bStrictNullTypesInArrays`、`bIgnoreVisibility`、`classMap` 和 `classFactories` 配置继续有效。
- setter、缩写 setter、继承属性、枚举、ArrayType/docblock、对象数组及 null 元素继续支持；输入键仅接受字段主键。
- 未知字段直接忽略且不记录日志，不为用户原始键建立进程级缓存。
- 单节点最多 1024 个输入键，整棵映射树最多 65536 个输入键，最大嵌套深度 100。
- 嵌套字段未传入或为 null 时跳过递归验证；空数组表示的嵌套对象仍执行子类规则，对象数组中的 null 元素跳过递归验证。普通对象数组与 `mapArray()` 继续保留 null 元素；写入不接受 null 的 variadic setter 时抛出 `MappingException`，不泄漏 PHP `TypeError`。
- `Mapper::map(null, $dto)` 返回默认 DTO；未安装验证器时，`DtoValidation::validate()` 在解析输入前直接 no-op，不触发输入类型或 key 预算异常。
- `Confirmed` 的确认字段遵循主字段 `primaryKey`，例如主键 `password` 对应 `password_confirmation`；验证器直接读取原始输入中的主字段和确认字段。
- `#[Valid]` 数组参数支持标量元素数组和多维 DTO 数组；空数组直接返回，标量元素数组保持原值，多维 DTO 数组按叶子元素验证和映射。
- `classMap` / `classFactories` 的注册键同时支持带或不带前导反斜杠；普通 `map()` / `mapArray()` 继续支持嵌套动态类型。
- 接口/抽象类属性的递归验证按 `classMap` 解析具体类后校验其规则（含 setter-only 嵌套字段）；未配置 `classMap` 的接口属性不参与递归验证，映射在缺少具体类时抛出异常。`classFactories` 只在映射阶段调用（工厂有副作用），其产出的具体类规则不参与验证，需要验证的多态输入请使用 `classMap`。`classMap` 的 callable 判别器必须是纯函数：验证与映射各调用一次，依赖外部状态的 callable 可能出现"验证 A 类、映射 B 类"。不建议在 DTO 属性上使用接口类型，推荐具体 DTO + `type` 判别字段。
- variadic setter 继续接受单个标量作为唯一实参。
- 字段主键必须唯一；别名与另一属性名冲突、多个字段共用别名都会在计划构建时抛出 `DtoException`。
- `#[JSONField]` 别名支持连字符等线上键名（旧 safe-key 拒绝逻辑已删除），但不得包含 `.` 或 `*`（Laravel 会将其解释为嵌套路径），否则在计划构建时抛出 `DtoException`：`#[JSONField('x-token')]` 合法，输入读取、验证规则键与响应输出键统一使用该别名。`#[RequestHeader]` 的 Header 键统一转小写后按 primaryKey 精确匹配（Header 名大小写不敏感是 RFC 7230 协议语义），标准连字符 Header 用别名显式声明，如 `#[JSONField('x-request-id')]`。
- `customKey` 与跨字段规则使用外部 primaryKey 路径，不再进行 canonical 字段路径转换。
- 联合类型统一按第一个成员的单类型处理：文档、验证、映射一致。`FooA|FooB` 按 `FooA` 映射；`DateTime|string` 按 `DateTime`；`int|string` 的反射首成员是 `string`，输入 `5` 会转成 `'5'`。首成员以 PHP `ReflectionUnionType::getTypes()` 为准（类成员排在内置类型之前，类与类按声明顺序）。需要多类型时推荐具体 DTO + 判别字段。

## 验证建议

升级后至少验证：

1. 别名字段的 HTTP 输入、验证错误、响应输出和 RPC 注入。
2. 嵌套 DTO、DTO 数组、setter 声明的数组元素类型。
3. 跨字段规则、`customKey`、非主键输入及未知字段忽略规则。
4. 清理并重建代理后的启动扫描和响应序列化。
5. 业务既有 Mapper 扩展配置、全局异常处理器中对 `MappingException` / `DtoException` 的捕获及关键请求的回归测试。
6. 联合类型字段：确认映射/文档按第一个成员处理；需要多态时改为具体 DTO + 判别字段。
