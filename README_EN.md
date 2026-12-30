# Hyperf DTO

[![Latest Stable Version](https://img.shields.io/packagist/v/tangwei/dto)](https://packagist.org/packages/tangwei/dto)
[![Total Downloads](https://img.shields.io/packagist/dt/tangwei/dto)](https://packagist.org/packages/tangwei/dto)
[![License](https://img.shields.io/packagist/l/tangwei/dto)](https://github.com/tw2066/dto)
[![PHP Version](https://img.shields.io/badge/php-%3E%3D8.1-blue)](https://www.php.net)

English | [中文](./README.md)

A Data Transfer Object (DTO) mapping and validation library for the [Hyperf](https://github.com/hyperf/hyperf) framework, leveraging PHP 8.1+ Attributes to provide an elegant solution for request parameter binding and validation.

## ✨ Features

- 🚀 **Auto Mapping** - Automatically map request parameters to PHP DTO classes
- 🎯 **Type Safety** - Leverage PHP 8.1+ type system for complete type hints
- 🔄 **Recursive Support** - Support for arrays, nested objects, and recursive structures (maximum nesting depth 100)
- ✅ **Data Validation** - Integrate with Hyperf validator, providing about 90 validation annotations
- 📝 **Multiple Parameter Sources** - Support Body, Query, FormData, Header, and more
- 🎨 **Elegant Code** - Based on PHP 8 Attributes for clean and readable code
- 🔧 **Easy to Extend** - Support custom validation rules and response field name conversion
- 📡 **RPC Support** - Compatible with parameter validation for JSON-RPC (TCP/HTTP) services

## 📋 Requirements

- PHP >= 8.1
- Hyperf ~3.1 or ~3.2
- Swoole >= 5.0
- (Optional) hyperf/validation - data validation
- (Optional) symfony/serializer + symfony/property-access - RPC object serialization

> **PHP 8.4 Property Hooks Note**: Using PHP 8.4 Property Hooks and asymmetric visibility in DTOs (including `#[Dto]` / `#[JSONField]` proxy generation and Hyperf annotation scanning) requires `nikic/php-parser ^5.6`, and is **only supported on Hyperf 3.2+** (Hyperf 3.1 uses `nikic/php-parser 4.x`, which cannot parse Property Hooks syntax).

## 📦 Installation

```bash
composer require tangwei/dto
```

After installation, the component will be automatically registered without any additional configuration.

## 📖 Quick Start

### Basic Usage

#### 1. Create a DTO Class

```php
namespace App\Request;

use Hyperf\DTO\Annotation\Validation\Required;
use Hyperf\DTO\Annotation\Validation\Integer;
use Hyperf\DTO\Annotation\Validation\Between;

class DemoQuery
{
    public string $name;

    #[Required]
    #[Integer]
    #[Between(1, 100)]
    public int $age;
}
```

#### 2. Use in Controller

```php
namespace App\Controller;

use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\DTO\Annotation\Contracts\RequestQuery;
use Hyperf\DTO\Annotation\Contracts\Valid;
use App\Request\DemoQuery;

#[Controller(prefix: '/user')]
class UserController
{
    #[GetMapping(path: 'info')]
    public function info(#[RequestQuery] #[Valid] DemoQuery $request): array
    {
        return [
            'name' => $request->name,
            'age' => $request->age,
        ];
    }
}
```

## 📚 Annotation Reference

### Parameter Source Annotations

> Namespace: `Hyperf\DTO\Annotation\Contracts`

#### RequestBody

Retrieve parameters from POST/PUT/PATCH request body

```php
use Hyperf\DTO\Annotation\Contracts\RequestBody;

#[PostMapping(path: 'create')]
public function create(#[RequestBody] CreateUserRequest $request)
{
    // $request will be automatically populated with data from the body
}
```

#### RequestQuery

Retrieve URL query parameters (GET parameters)

```php
use Hyperf\DTO\Annotation\Contracts\RequestQuery;

#[GetMapping(path: 'list')]
public function list(#[RequestQuery] QueryRequest $request)
{
    // $request will be automatically populated with query parameters
}
```

#### RequestFormData

Retrieve form request data (Content-Type: multipart/form-data)

```php
use Hyperf\DTO\Annotation\Contracts\RequestFormData;

#[PostMapping(path: 'upload')]
public function upload(#[RequestFormData] UploadRequest $formData)
{
    // $formData will be automatically populated with form data
    // File uploads need to be retrieved via $this->request->file('field_name')
}
```

#### RequestHeader

Retrieve request header information (at most one `RequestHeader` parameter per method):

```php
use Hyperf\DTO\Annotation\Contracts\RequestHeader;

#[GetMapping(path: 'info')]
public function info(#[RequestHeader] HeaderRequest $headers)
{
    // $headers will be automatically populated with request header data
}
```

Header names are case-insensitive (RFC 7230); the component lowercases all header keys before mapping. Standard headers use hyphenated names (such as `X-Token` → `x-token`), which do not match camelCase property names, so declare the lowercase wire key explicitly as an alias with `#[JSONField]`:

```php
use Hyperf\DTO\Annotation\JSONField;

class HeaderRequest
{
    #[JSONField('x-token')]
    public string $xToken = '';

    #[JSONField('x-request-id')]
    public string $xRequestId = '';

    #[JSONField('authorization')]
    public string $authorization = '';
}
```

Properties without an alias are matched exactly by property name; since header keys are lowercased, unaliased property names must be all lowercase (for example `xrequestid`). camelCase properties should declare the lowercase wire key explicitly as an alias. The alias is used for both validation rule keys and response output keys, keeping input and output consistent.

#### Valid

Enable validation, must be used together with other parameter source annotations

```php
#[PostMapping(path: 'create')]
public function create(#[RequestBody] #[Valid] CreateUserRequest $request)
{
    // Request parameters will be validated first; validation failure will throw an exception
}
```

### Combined Usage

You can combine multiple parameter sources in the same method:

```php
#[PutMapping(path: 'update/{id}')]
public function update(
    int $id,
    #[RequestBody] #[Valid] UpdateRequest $body,
    #[RequestQuery] QueryRequest $query,
    #[RequestHeader] HeaderRequest $headers
) {
    // Retrieve Body, Query, and Header parameters simultaneously
}
```

> ⚠️ **Note**:
> - `RequestBody`, `RequestQuery`, and `RequestFormData` are mutually exclusive on the same parameter; only one can be applied
> - `RequestBody` and `RequestFormData` cannot be used on different parameters of the same method at the same time
> - Violating these constraints throws `Hyperf\DTO\Exception\DtoException` during the startup scan, exposing the error early

## 📝 Complete Examples

### Controller Example

```php
namespace App\Controller;

use Hyperf\HttpServer\Annotation\Controller;
use Hyperf\HttpServer\Annotation\GetMapping;
use Hyperf\HttpServer\Annotation\PostMapping;
use Hyperf\HttpServer\Annotation\PutMapping;
use Hyperf\DTO\Annotation\Contracts\RequestBody;
use Hyperf\DTO\Annotation\Contracts\RequestQuery;
use Hyperf\DTO\Annotation\Contracts\RequestFormData;
use Hyperf\DTO\Annotation\Contracts\Valid;

#[Controller(prefix: '/demo')]
class DemoController
{
    #[GetMapping(path: 'query')]
    public function query(#[RequestQuery] #[Valid] DemoQuery $request): array
    {
        return [
            'name' => $request->name,
            'age' => $request->age,
        ];
    }

    #[PostMapping(path: 'create')]
    public function create(#[RequestBody] #[Valid] CreateRequest $request): array
    {
        // Handle creation logic
        return ['id' => 1, 'message' => 'Created successfully'];
    }

    #[PutMapping(path: 'update')]
    public function update(
        #[RequestBody] #[Valid] UpdateRequest $body,
        #[RequestQuery] QueryParams $query
    ): array {
        // Use both Body and Query parameters
        return ['message' => 'Updated successfully'];
    }

    #[PostMapping(path: 'upload')]
    public function upload(#[RequestFormData] UploadRequest $formData): array
    {
        $file = $this->request->file('photo');
        // Handle file upload
        return ['message' => 'Uploaded successfully'];
    }
}
```

### DTO Class Examples

#### Simple DTO

```php
namespace App\Request;

use Hyperf\DTO\Annotation\Validation\Required;
use Hyperf\DTO\Annotation\Validation\Integer;
use Hyperf\DTO\Annotation\Validation\Between;
use Hyperf\DTO\Annotation\Validation\Email;

class CreateRequest
{
    #[Required]
    public string $name;

    #[Required]
    #[Email]
    public string $email;

    #[Required]
    #[Integer]
    #[Between(18, 100)]
    public int $age;
}
```

#### Nested Object DTO

Nested objects are mapped recursively and validated using the annotations on the nested class. A missing or null nested value is skipped; an empty array representing a nested object still runs the nested rules. Object arrays validate every non-null element.

```php
namespace App\Request;

class UserRequest
{
    public string $name;
    
    public int $age;
    
    // Nested object
    public Address $address;
}

class Address
{
    public string $province;
    
    public string $city;
    
    public string $street;
}
```

#### Array Type DTO

```php
namespace App\Request;

use Hyperf\DTO\Annotation\ArrayType;

class BatchRequest
{
    /**
     * @var int[]
     */
    public array $ids;

    /**
     * @var User[]
     */
    public array $users;
    
    // Use ArrayType annotation to explicitly specify type (takes precedence over @var)
    #[ArrayType(User::class)]
    public array $members;

    // Simple types can also use the PhpType enum
    #[ArrayType(\Hyperf\DTO\Type\PhpType::INT)]
    public array $scores;
}
```

#### JSON Array Request Body

Declare the controller method parameter as `array` and specify the element type with a `@param` annotation to map and validate a JSON array item by item:

```php
/**
 * @param User[] $users
 */
#[PostMapping(path: 'batch')]
public function batch(#[RequestBody] #[Valid] array $users): array
{
    // $users is User[], each element is validated and mapped
}
```

#### Enums

PHP 8.1+ BackedEnums can be used directly as property types; mapping converts them by value automatically:

```php
enum Status: int
{
    case ACTIVE = 1;
    case DISABLED = 0;
}

class UserRequest
{
    public Status $status; // Request value 1 is mapped to Status::ACTIVE
}
```

#### Custom Field Names

```php
namespace App\Request;

use Hyperf\DTO\Annotation\JSONField;

class ApiRequest
{
    // Map user_name from the request to userName and serialize it back as user_name
    #[JSONField('user_name')]
    public string $userName;
    
    #[JSONField('user_age')]
    public int $userAge;
}
```

In 4.0, `JSONField` only describes the mapping between an external alias and a PHP property; it no longer generates an input setter. Normal mapping, validation, and RPC input accept only the field's `primaryKey`: the explicit `JSONField` alias when present, otherwise the PHP property name. Property-name/alias interchange and implicit setter, case, hyphen, or underscore variants are not accepted. When a primary key and other keys are submitted together, only the primary key is read; non-primary keys are ignored without logging by default. Validation errors returned to clients still use the external alias. Aliases must not contain `.` or `*` (Laravel interprets them as nested paths), otherwise a `DtoException` is thrown while building the mapping plan. See [UPGRADE-4.0.md](UPGRADE-4.0.md).

## ✅ Data Validation

### Built-in Validation Annotations

> First, install the Hyperf validator: `composer require hyperf/validation`

This library provides 90+ validation annotations (namespace `Hyperf\DTO\Annotation\Validation`), one-to-one with Laravel validation rules. Common ones include:

| Category | Annotations |
|------|------|
| Required | `Required`, `RequiredIf`, `RequiredUnless`, `RequiredWith`, `RequiredWithAll`, `RequiredWithout`, `RequiredWithoutAll`, `RequiredArrayKeys`, `Present`, `Filled` |
| Type | `Integer`, `Numeric`, `Boolean`, `Str`, `Arr`, `File`, `Image`, `Json`, `Decimal` |
| Size | `Between`, `Min`, `Max`, `Size`, `Digits`, `DigitsBetween`, `MinDigits`, `MaxDigits`, `MultipleOf`, `Dimensions` (image dimensions) |
| Format | `Email`, `Url`, `ActiveUrl`, `Ip`, `Ipv4`, `Ipv6`, `Date`, `DateEquals`, `DateFormat`, `Uuid`, `Ulid`, `Regex`, `NotRegex`, `MacAddress`, `HexColor`, `Lowercase`, `Uppercase`, `Ascii`, `Timezone` |
| String | `Alpha`, `AlphaNum`, `AlphaDash`, `StartsWith`, `EndsWith`, `DoesntStartWith`, `DoesntEndWith`, `Contains` |
| Comparison | `Gt`, `Gte`, `Lt`, `Lte`, `Same`, `Different`, `Confirmed`, `Before`, `After`, `BeforeOrEqual`, `AfterOrEqual` |
| Enum | `In`, `NotIn`, `InArray`, `Distinct` |
| File | `Mimes`, `Mimetypes`, `Extensions` |
| Database | `Unique`, `Exists` (accepts a Model class name to resolve the table automatically) |
| Exclusion | `Exclude`, `ExcludeIf`, `ExcludeUnless`, `ExcludeWith`, `ExcludeWithout`, `Prohibits`, `Missing`, `MissingIf`, `MissingUnless`, `MissingWith`, `MissingWithAll` |
| Other | `Nullable`, `Sometimes`, `Bail`, `Accepted`, `AcceptedIf`, `Declined`, `Validation` (custom rules) |

### Usage Examples

#### Basic Validation

```php
use Hyperf\DTO\Annotation\Validation\Required;
use Hyperf\DTO\Annotation\Validation\Integer;
use Hyperf\DTO\Annotation\Validation\Between;

class DemoQuery
{
    #[Required]
    public string $name;

    #[Required]
    #[Integer]
    #[Between(1, 100)]
    public int $age;
}
```

Enable validation in the controller using the `#[Valid]` annotation:

```php
#[GetMapping(path: 'query')]
public function query(#[RequestQuery] #[Valid] DemoQuery $request)
{
    // Parameters have been validated
}
```

#### Custom Error Messages

```php
class UserRequest
{
    #[Required("Username cannot be empty")]
    public string $name;

    #[Between(18, 100, "Age must be between 18 and 100")]
    public int $age;
}
```

#### Using Validation Annotation

The `Validation` annotation supports Laravel-style validation rules. Validation rules, cross-field references, and `customKey` use the same external primaryKey as the request: the `JSONField` alias when present, otherwise the PHP property name. The validator reads the original input directly, and validation errors use that primaryKey without canonical data conversion:

```php
use Hyperf\DTO\Annotation\Validation\Validation;

class ComplexRequest
{
    // Use pipe separator for multiple rules
    #[Validation("required|string|min:3|max:50")]
    public string $username;

    // Array element validation
    #[Validation("integer", customKey: 'ids.*')]
    public array $ids;
}
```

> ⚠️ **Note**: String-form rules are split by `|` and parameters are extracted by `:`, so rules containing `|` or `:` (such as `regex:/^(a|b)$/` or `date_format:H:i`) are split incorrectly. For regex rules, use the dedicated `Regex` annotation or the array form.

### Custom Validation Rules

Create custom validation rules by extending the `BaseValidation` class:

```php
namespace App\Validation;

use Attribute;
use Hyperf\DTO\Annotation\Validation\BaseValidation;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::IS_REPEATABLE)]
class Phone extends BaseValidation
{
    protected $rule = 'regex:/^1[3-9]\\d{9}$/';
    
    public function __construct(string $messages = 'Invalid phone number format')
    {
        parent::__construct($messages);
    }
}
```

Use custom validation:

```php
use App\Validation\Phone;

class RegisterRequest
{
    #[Required]
    #[Phone]
    public string $mobile;
}
```

## ⚙️ Configuration

The component works without configuration. To customize it, create `config/autoload/dto.php` (or `api_docs.php`):

```php
<?php

use Hyperf\DTO\Type\Convert;

return [
    // Enable scan cache (recommended true in production; pre-generate proxy files during deployment)
    'scan_cacheable' => false,

    // Directory for generated DTO proxy files
    'proxy_dir' => BASE_PATH . '/runtime/container/proxy/',

    // Property default value level:
    // 0 - inject no defaults (jsonSerialize falls back via ??; recommended)
    // 1 - inject defaults for simple type properties (int=0, string='', array=[], bool=false)
    // 2 - on top of 1, make class type properties nullable with null default
    'dto_default_value_level' => 0,

    // Global response field name conversion (camel / studly / snake / none / custom)
    'responses_global_convert' => Convert::SNAKE,
];
```

> ⚠️ Note: `scan_cacheable` is read as a **top-level** configuration key. If you use a dedicated `dto.php` config file, make sure the key sits at the config root.

## 🔧 Advanced Features

### Manual Mapping

Outside HTTP request handling, you can use the `Hyperf\DTO\Mapper` static facade directly. Regular mapping is driven by JsonMapper's class-level field plan; HTTP `#[Valid]` requests first validate the raw input against external primaryKeys and then map it with the same field plan.

#### Mapper::map

`Mapper::map(mixed $data, object $object): object` maps an array or object onto an **already instantiated** DTO and returns the same instance:

```php
use Hyperf\DTO\Mapper;

class User
{
    public string $name = '';

    public int $age = 0;
}

$user = Mapper::map(['name' => 'tom', 'age' => '20'], new User());
// $user->name === 'tom'
// $user->age === 20 (converted to the property type; string input works)
```

Mapping rules:

- Input can be an array, a plain object (public properties are read) or a `Traversable` (converted via iterator); `null` is treated as empty input and all fields keep their default values
- Only the primary keys in the DTO field plan are read: the `#[JSONField]` alias when present, otherwise the property name; undeclared keys are ignored
- Values are converted to the property type: simple types via `settype`; nested DTOs are mapped recursively; `Foo[]` (including element types declared via `@var` / `#[ArrayType]`) are mapped element by element with their original keys preserved; BackedEnums are converted by value
- Fields missing from the input are not written and keep the object's default values
- **No validation is performed**: `Mapper::map()` only maps; validation runs only through the HTTP/RPC `#[Valid]` flow

#### Other Mapping Entrypoints

```php
// Array → array of DTOs (empty input returns []; Arrayable is supported)
$users = Mapper::mapArray($list, User::class);

// Copy properties between objects (calls toArray() first when source is Arrayable; returns null when source is null)
$response = Mapper::copyProperties($model, new UserResponse());
```

#### Notes

- `Mapper::map()` internally calls `JsonMapper::simpleMap()`; `JsonMapper::map()` is disabled and throws `BadMethodCallException` when called, so use the `Mapper` facade or `simpleMap()`
- The second parameter is typed `object`, so it must be an instantiated object; class name strings are not accepted
- Scalar input throws `Hyperf\DTO\Exception\DtoException`; failed field writes (for example `null` assigned to a non-nullable property) throw `Hyperf\DTO\Exception\MappingException` (a subclass of `DtoException`)
- The shared instance used by `Mapper` has strict modes disabled by default (`bEnforceMapType`, `bStrictNullTypes` and `bStrictNullTypesInArrays` are all `false`), so array input is allowed and `null` handling is lenient. To configure `classMap` / `classFactories`, obtain the shared instance via `Mapper::getJsonMapper()`; it is shared with HTTP/RPC mapping, so the configuration applies to all mappings that go through `Mapper`
- A single node may contain at most 1024 keys, the whole tree at most 65536 keys, and nesting is limited to 100 levels; exceeding these limits throws `Hyperf\DTO\Exception\MappingException`

### Response Field Name Conversion

#### Class-level Conversion

```php
use Hyperf\DTO\Annotation\Dto;
use Hyperf\DTO\Type\Convert;

#[Dto(responseConvert: Convert::SNAKE)]
class UserResponse
{
    public string $userName; // serialized as user_name
    public int $loginCount;  // serialized as login_count
}
```

#### Global Conversion

Set `responses_global_convert` in the configuration (see the "Configuration" section above). The class-level `#[Dto]` annotation takes precedence.

#### Custom Conversion

Before using `Convert::CUSTOM`, register the conversion closure (for example in a `BootApplication` listener):

```php
use Hyperf\DTO\Type\ConvertCustom;

ConvertCustom::setClosure(fn (string $name) => 'prefix_' . $name);
```

### Events

The component dispatches events during startup; listen to them to extend behavior:

| Event | Timing |
|------|------|
| `Hyperf\DTO\Event\BeforeDtoStart` | Mainly used to trigger DTO scanning manually in automated tests |
| `Hyperf\DTO\Event\AfterDtoStart` | Dispatched after route scanning of each server completes; carries the server config and router |

### RPC Support

In JSON-RPC services, RPC input parameters uniformly use Symfony's `NormalizerInterface::denormalize` (including nested DTOs and BackedEnums); validation is performed by `DtoValidation` reading the original array via external primaryKey. When returning PHP objects, configure `ObjectNormalizerAspect` to intercept `AbstractObjectNormalizer::denormalize` and replace default serialization with `Mapper::map()`, avoiding Symfony's full object graph traversal for responses.

#### 1. Install Dependencies

```bash
composer require symfony/serializer ^5.0|^6.0
composer require symfony/property-access ^5.0|^6.0
```

#### 2. Configure Aspect

Add to `config/autoload/aspects.php`:

```php
return [
    \Hyperf\DTO\Aspect\ObjectNormalizerAspect::class,
];
```

#### 3. Configure Dependencies

Add to `config/autoload/dependencies.php`:

```php
use Hyperf\Serializer\SerializerFactory;
use Hyperf\Serializer\Serializer;

return [
    Hyperf\Contract\NormalizerInterface::class => new SerializerFactory(Serializer::class),
];
```

RPC input uniformly uses `NormalizerInterface::denormalize()`; `ObjectNormalizerAspect` intercepts Symfony's `denormalize` to ensure response serialization uses the DTO field mapping plan from `Mapper::map()`.

## 💡 Best Practices

### 1. DTO Class Structure Design

- Create independent DTO classes for different request types
- Use meaningful class names, such as `CreateUserRequest`, `UpdateUserRequest`
- Store Request DTOs and Response DTOs separately
- **Prefer concrete classes over interfaces for property types.** A DTO describes a data shape; an interface-typed property means the shape is only known at runtime, and validation, mapping, and API documentation generation all need extra type resolution. For polymorphism, prefer a flat structure with a concrete DTO plus a `type` discriminator. When an interface or abstract class property is unavoidable, declare the concrete class explicitly via `classMap` (both validation and mapping resolve through `classMap`); without it, interface properties skip recursive validation and mapping throws an exception. Note that `classFactories` is only invoked during mapping, and the concrete classes it produces do not contribute validation rules; use `classMap` for inputs that need validation.

### 2. Validation Rules

- Prefer built-in validation annotations for code readability
- Use `Validation` annotation for complex validation
- Encapsulate common validation rules as custom annotations

### 3. Error Handling

Validation failures throw `Hyperf\Validation\ValidationException` exceptions, which can be handled uniformly through an exception handler:

```php
namespace App\Exception\Handler;

use Hyperf\ExceptionHandler\ExceptionHandler;
use Hyperf\Validation\ValidationException;
use Psr\Http\Message\ResponseInterface;
use Hyperf\HttpMessage\Stream\SwooleStream;

class ValidationExceptionHandler extends ExceptionHandler
{
    public function handle(\Throwable $throwable, ResponseInterface $response)
    {
        if ($throwable instanceof ValidationException) {
            $this->stopPropagation();
            return $response->withStatus(422)->withBody(
                new SwooleStream(json_encode([
                    'code' => 422,
                    'message' => 'Validation failed',
                    'errors' => $throwable->validator->errors()->toArray(),
                ]))
            );
        }
        return $response;
    }

    public function isValid(\Throwable $throwable): bool
    {
        return $throwable instanceof ValidationException;
    }
}
```

### 4. Production Deployment

- Set `scan_cacheable = true` and run the scan once during build/release to pre-generate proxy files (`runtime/container/proxy/*.dto.proxy.php`), so runtime loads them directly and startup cost is reduced
- When `scan_cacheable = false`, proxy files are rebuilt automatically after their source file's mtime changes
- In 4.0, proxies are only responsible for response serialization and no longer generate input alias setters; the proxy cache does not check the generator version, so consider clearing and rebuilding the old proxy directory after upgrading

### 5. Union Types

Union-typed DTO properties (for example `FooA|FooB` or `DateTime|string`) are uniformly handled as the **single first union member**: documentation, validation, and mapping use the same type.

- `FooA|FooB` becomes `FooA`, regardless of whether it uses a wide/untyped setter, no setter, or a union-typed setter; `FooB` fields are not preserved.
- `DateTime|string` becomes `DateTime`; a string input is handled as `DateTime` and may throw `Hyperf\DTO\Exception\MappingException`.
- The first reflection member of `int|string` is `string`, so `5` is converted to `'5'`.
- "First member" follows PHP `ReflectionUnionType::getTypes()`: class members come before built-in types, and class-to-class order follows the declaration.
- For native union types, documentation/validation and mapping are aligned; `classMap` callables/scalar targets and interface properties without `classMap` remain known differences.
- For multiple shapes, prefer a concrete DTO with a `type` discriminator instead of relying on runtime union branches.

## 📚 FAQ

### Q: Why isn't validation working?

A: Please ensure:
1. The `hyperf/validation` component is installed
2. The `#[Valid]` annotation is added to the controller method parameter
3. Validation annotations are added to properties in the DTO class

### Q: How to handle nested arrays?

A: Use PHPDoc or the `ArrayType` annotation:

```php
/**
 * @var User[]
 */
public array $users;

// Or
#[ArrayType(User::class)]
public array $users;
```

### Q: Can RequestBody and RequestFormData be used together?

A: No. These two annotations are mutually exclusive as they handle different request types.

### Q: How to handle file uploads?

A: Use the `RequestFormData` annotation, then retrieve the file via `$this->request->file()`.

### Q: How do nested DTO validation rules work?

A: After the outer DTO passes validation, the component recursively validates nested objects (including every non-null element of object arrays) using the validation annotations on the nested class's properties. When a nested field is absent or null, recursive validation is skipped; an empty array still triggers the child class rules, so add `#[Required]` on the outer property if the field must be present.

### Q: Is there a limit on DTO nesting depth?

A: Yes. The maximum nesting depth is 100 to prevent infinite recursion from circular references; exceeding it throws `DtoException`.

## 🔗 Related Links

- [Hyperf Official Documentation](https://hyperf.wiki)
- [Hyperf Validation](https://hyperf.wiki/3.1/#/en/validation)
- [PHP Attributes](https://www.php.net/manual/en/language.attributes.php)

## 📝 Contributing

Issues and Pull Requests are welcome!

1. Fork this repository
2. Create a feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

## 📜 License

[MIT License](LICENSE)

## ❤️ Acknowledgments

- [Hyperf](https://github.com/hyperf/hyperf) - Excellent coroutine PHP framework
- [JsonMapper](https://github.com/cweiske/jsonmapper) - JSON to PHP object mapping library

---

If this project helps you, please give it a ⭐ Star!
