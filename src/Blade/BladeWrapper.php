<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Str;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;

/**
 * Compiles an anonymous Blade component into an OPcache-friendly PHP function.
 *
 * Fixes two defects found in upstream Blaze:
 * 1. Prop shadowing (`$app`, `$errors`, `$__livewire`, `$_instance`):
 *    extracts `$__slots` and `$__data` FIRST, and initializes default globals
 *    only when not already provided as a component prop.
 * 2. `@aware` / `@props` inside `@php` or PHP comments:
 *    uses {@see DirectiveParser} so comment text never triggers compilation errors.
 */
final class BladeWrapper
{
    /** @var array<string, string> */
    private static array $functionNameCache = [];

    public function __construct(
        private readonly LaravelBladeCompiler $blade,
    ) {}

    public static function functionName(string $path): string
    {
        if (isset(self::$functionNameCache[$path])) {
            return self::$functionNameCache[$path];
        }

        $real = realpath($path);
        $name = 'perf_blade_'.hash('xxh128', $real !== false ? $real : $path);

        if ($real !== false) {
            self::$functionNameCache[$path] = $name;
        }

        return $name;
    }

    public function wrap(
        string $source,
        string $path,
        bool $folding = false,
        ?string $customFunctionName = null,
        bool $minifyWhitespace = false,
    ): string {
        $parsed = DirectiveParser::parse($source);
        $functionName = $customFunctionName ?? (($folding ? '__' : '').self::functionName($path));

        $bodySource = DirectiveParser::stripMetaDirectives($source);
        $bodySource = self::compileUnblazeBlocks($bodySource);

        $compiledBody = $this->blade->compileString($bodySource);
        [$imports, $compiledBody] = PhpImportHoister::extract($compiledBody);

        if ($minifyWhitespace) {
            $compiledBody = BladeWhitespaceCompactor::compact($compiledBody);
        }

        $usesThis = str_contains($source, '$this')
            || str_contains($source, '@entangle')
            || str_contains($source, '@script')
            || str_contains($source, '@assets');

        $haystack = $source."\n".$compiledBody;
        $globalsPhp = $this->compileSafeGlobals($source, $compiledBody);
        $needsAttributes = str_contains($haystack, '$attributes');
        $needsLaravelSlots = str_contains($haystack, '$__laravel_slots');
        $needsSlot = $needsLaravelSlots || str_contains($haystack, '$slot');
        $needsPropKeys = str_contains($globalsPhp, '$__propKeys');

        $useDirectProps = DirectPropsCompiler::canUse(
            parsed: $parsed,
            source: $source,
            compiledBody: $compiledBody,
            folding: $folding,
            usesThis: $usesThis,
            needsPropKeys: $needsPropKeys,
            needsLaravelSlots: $needsLaravelSlots,
        );
        $needsEnv = ! $useDirectProps || str_contains($compiledBody, '$__env') || str_contains($globalsPhp, '$__env');

        $out = "<?php\n";

        if (! $folding) {
            $out .= "declare(strict_types=1);\n";
        }

        if ($imports !== '') {
            $out .= $imports."\n";
        }

        $out .= sprintf("if (! function_exists('%s')) {\n", $functionName);
        $out .= sprintf(
            "function %s(\\Olgun\\PagePerformance\\Blade\\BladeRuntime \$__perfBlade, array \$__data = [], array \$__attributes = [], array|string \$__slots = [], ?object \$__this = null, array \$__boundKeys = []): void {\n",
            $functionName,
        );

        if ($usesThis) {
            $out .= "\$__perfFn = static function () use (\$__perfBlade, \$__data, \$__attributes, \$__slots, \$__boundKeys): void {\n";
        }

        if ($needsEnv) {
            $out .= "\$__env = \$__perfBlade->env();\n";
        }

        $standardEcho = ParentEchoOptimizer::isStandardEcho($this->blade);
        $slotIsRawString = false;

        if ($useDirectProps) {
            $baglessBody = ($needsAttributes && $standardEcho)
                ? BladeEscaper::tryEliminateAttributeBag($compiledBody)
                : null;

            if ($baglessBody !== null) {
                $compiledBody = $baglessBody;
            }

            $slotIsRawString = $needsSlot
                && ! isset($parsed->props['slot'])
                && ! isset($parsed->aware['slot'])
                && BladeEscaper::isSlotEchoOnly($compiledBody, $standardEcho);

            if ($needsAttributes) {
                $out .= $this->compileBoundSanitizationPhp($parsed->props);
            }
            $out .= "if (isset(\$__attributes['attributes'])) { \$__attributes = \$__perfBlade->mergeAttributes(\$__attributes); }\n";
            $out .= DirectPropsCompiler::emit($parsed, $needsAttributes, $needsSlot, $slotIsRawString);

            if ($needsAttributes && $baglessBody === null) {
                $out .= "\$attributes = new \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag(\$__attributes);\n";
            }

            $out .= $globalsPhp;
        } else {
            $out .= "if (is_string(\$__slots)) { \$__slots = ['slot' => new \\Olgun\\PagePerformance\\Blade\\BladeSlot(\$__slots)]; }\n";
            $out .= "\$__perfShared = \$__env->getShared();\n";
            $out .= "unset(\$__perfShared['__env'], \$__perfShared['app'], \$__perfShared['errors'], \$__perfShared['__perfBlade'], \$__perfShared['__data'], \$__perfShared['__attributes'], \$__perfShared['__slots'], \$__perfShared['__this'], \$__perfShared['__boundKeys'], \$__perfShared['__propKeys'], \$__perfShared['attributes'], \$__perfShared['slot'], \$__perfShared['__laravel_slots']);\n";

            if ($parsed->props !== []) {
                if ($needsAttributes) {
                    $out .= $this->compileBoundSanitizationPhp($parsed->props);
                }
                $out .= "if (array_key_exists('attributes', \$__attributes)) { \$__attributes = \$__perfBlade->mergeAttributes(\$__attributes); }\n";
                $out .= "if ((\$__data['attributes'] ?? null) instanceof \\Illuminate\\View\\ComponentAttributeBag) { \$__attributes = \$__perfBlade->mergeAttributes(array_merge(\$__attributes, ['attributes' => \$__data['attributes']])); unset(\$__data['attributes']); }\n";
                $out .= $this->compilePropsPhp($parsed->props);
            } else {
                $out .= $this->compileAnonymousAttributesPhp($needsAttributes);
            }

            if ($parsed->aware !== []) {
                $out .= $this->compileAwarePhp($parsed->aware);
            }

            if ($needsSlot) {
                $out .= "\$__slots['slot'] ??= new \\Olgun\\PagePerformance\\Blade\\BladeSlot('');\n";
            }

            if ($needsLaravelSlots) {
                $out .= "\$__laravel_slots = array_merge(['__default' => \$__slots['slot']], \$__slots);\n";
            }

            if ($needsPropKeys) {
                $out .= "\$__propKeys = array_keys(\$__data);\n";
            }

            $out .= "if (\$__slots !== []) { extract(\$__slots, EXTR_SKIP); }\n";
            $out .= "if (\$__data !== []) { extract(\$__data, EXTR_SKIP); }\n";

            if ($needsAttributes) {
                $out .= "\$attributes = new \\Olgun\\PagePerformance\\Blade\\BladeAttributeBag(\$__attributes);\n";
            }

            $out .= $globalsPhp;
            $out .= "if (\$__perfShared !== []) { extract(\$__perfShared, EXTR_SKIP); }\n";
            $out .= $needsPropKeys
                ? "unset(\$__perfShared, \$__data, \$__attributes, \$__slots, \$__boundKeys, \$__propKeys);\n"
                : "unset(\$__perfShared, \$__data, \$__attributes, \$__slots, \$__boundKeys);\n";
        }

        $canDirectSlotHtml = $useDirectProps
            && $needsSlot
            && ! $slotIsRawString
            && ! isset($parsed->props['slot'])
            && ! isset($parsed->aware['slot'])
            && preg_match('/\$slot\s*=/', $compiledBody) !== 1;
        $compiledBody = BladeEscaper::rewriteCompiledBody($compiledBody, $canDirectSlotHtml, $standardEcho, $slotIsRawString);

        // Match Laravel PhpEngine::evaluatePath()'s `ltrim(ob_get_clean())`:
        // static-starting bodies emit directly with zero buffer overhead, while
        // PHP-starting bodies (e.g. `@php ... @if(...)    {{ $html }} @endif`)
        // buffer and ltrim so leading indentation never leaks as visible spaces.
        $trimmedBody = self::stripLeadingNoopPhpAndWhitespace($compiledBody);
        $out .= ($trimmedBody !== '' && str_starts_with($trimmedBody, '<?'))
            ? "ob_start();\ntry {\n?>".$trimmedBody."<?php\necho ltrim((string) ob_get_clean());\n} catch (\\Throwable \$__perfErr) {\nob_end_clean();\nthrow \$__perfErr;\n}\n"
            : '?>'.$trimmedBody."<?php\n";

        if ($usesThis) {
            $out .= "};\n";
            $out .= "if (\$__this !== null) { \$__perfFn->call(\$__this); } else { \$__perfFn(); }\n";
        }

        $out .= "}\n}\n";

        return $out;
    }

    /**
     * @param  array<string, array{hasDefault: bool, defaultPhp: string}>  $props
     */
    private function compilePropsPhp(array $props): string
    {
        $lines = [];

        foreach ($props as $name => $meta) {
            $kebab = Str::kebab($name);
            $varKey = var_export($name, true);

            if ($kebab === $name) {
                $lines[] = $meta['hasDefault']
                    ? sprintf('$__data[%1$s] = ($__data[%1$s] ?? ($__attributes[%1$s] ?? ($__perfShared[%1$s] ?? null))) ?? %2$s; unset($__attributes[%1$s]);', $varKey, $meta['defaultPhp'])
                    : sprintf('if (! array_key_exists(%1$s, $__data) && array_key_exists(%1$s, $__attributes)) { $__data[%1$s] = $__attributes[%1$s]; } unset($__attributes[%1$s]);', $varKey);
            } else {
                $kebabKey = var_export($kebab, true);
                $lines[] = $meta['hasDefault']
                    ? sprintf('$__data[%1$s] = ($__data[%1$s] ?? ($__attributes[%1$s] ?? ($__attributes[%2$s] ?? ($__perfShared[%1$s] ?? null)))) ?? %3$s; unset($__attributes[%1$s], $__attributes[%2$s]);', $varKey, $kebabKey, $meta['defaultPhp'])
                    : sprintf('if (! array_key_exists(%1$s, $__data)) { if (array_key_exists(%1$s, $__attributes)) { $__data[%1$s] = $__attributes[%1$s]; } elseif (array_key_exists(%2$s, $__attributes)) { $__data[%1$s] = $__attributes[%2$s]; } } unset($__attributes[%1$s], $__attributes[%2$s]);', $varKey, $kebabKey);
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Sanitize bound attributes that stay in `$attributes` (skipping `@props` keys)
     * BEFORE merging any forwarded parent bag so forwarded values are never double-escaped.
     *
     * @param  array<string, array{hasDefault: bool, defaultPhp: string}>  $props
     */
    private function compileBoundSanitizationPhp(array $props): string
    {
        $propKeyEntries = [];

        foreach (array_keys($props) as $name) {
            $propKeyEntries[$name] = var_export($name, true).' => true';
            $kebab = Str::kebab($name);
            $propKeyEntries[$kebab] = var_export($kebab, true).' => true';
        }

        $propMapPhp = '['.implode(', ', $propKeyEntries).']';

        return 'if ($__boundKeys !== []) { $__perfPropMap = '.$propMapPhp.'; foreach ($__boundKeys as $__bk => $__ig) { if (array_key_exists($__bk, $__attributes) && ! isset($__perfPropMap[$__bk])) { $__attributes[$__bk] = \\Illuminate\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute($__attributes[$__bk]); } } unset($__perfPropMap, $__bk, $__ig); }'."\n";
    }

    /**
     * Match Laravel's `AnonymousComponent::data()` when a component has no `@props`:
     * expose raw caller attributes as camelCase variables while sanitizing bound values in `$attributes`.
     */
    private function compileAnonymousAttributesPhp(bool $needsAttributes): string
    {
        $php = "if (\$__attributes !== []) { foreach (\$__attributes as \$__ak => \$__av) { if (\$__ak === 'attributes' || \$__ak === 'slot') { continue; } \$__ck = str_contains((string) \$__ak, '-') ? \\Illuminate\\Support\\Str::camel((string) \$__ak) : (string) \$__ak; if (! array_key_exists(\$__ck, \$__data)) { \$__data[\$__ck] = \$__av; } } unset(\$__ak, \$__av, \$__ck); }\n";

        if ($needsAttributes) {
            $php .= "if (\$__boundKeys !== []) { foreach (\$__boundKeys as \$__bk => \$__ig) { if (array_key_exists(\$__bk, \$__attributes)) { \$__attributes[\$__bk] = \\Illuminate\\View\\Compilers\\BladeCompiler::sanitizeComponentAttribute(\$__attributes[\$__bk]); } } unset(\$__bk, \$__ig); }\n";
        }

        $php .= "if (array_key_exists('attributes', \$__attributes)) { \$__parentBag = \$__attributes['attributes'] instanceof \\Illuminate\\View\\ComponentAttributeBag ? \$__attributes['attributes'] : null; \$__attributes = \$__perfBlade->mergeAttributes(\$__attributes); if (\$__parentBag !== null) { foreach (\$__parentBag->getAttributes() as \$__ak => \$__av) { if (\$__ak === 'attributes' || \$__ak === 'slot') { continue; } \$__ck = str_contains((string) \$__ak, '-') ? \\Illuminate\\Support\\Str::camel((string) \$__ak) : (string) \$__ak; if (! array_key_exists(\$__ck, \$__data)) { \$__data[\$__ck] = \$__av; } } unset(\$__ak, \$__av, \$__ck); } unset(\$__parentBag); }\n";
        $php .= "if ((\$__data['attributes'] ?? null) instanceof \\Illuminate\\View\\ComponentAttributeBag) { \$__attributes = \$__perfBlade->mergeAttributes(array_merge(\$__attributes, ['attributes' => \$__data['attributes']])); unset(\$__data['attributes']); }\n";

        return $php;
    }

    /**
     * Strip leading whitespace and comment-only PHP tags (such as Blade's
     * PATH markers or Blaze version comments) so static-starting templates
     * emit direct HTML without runtime `ob_start()` / `ltrim()` overhead.
     */
    private static function stripLeadingNoopPhpAndWhitespace(string $compiled): string
    {
        $trimmed = ltrim($compiled);

        while (preg_match('/^\A<\?php\s*(?:(?:\/\/[^\n]*|#[^\n]*|\/\*.*?\*\/)\s*)+\?>/s', $trimmed, $m) === 1) {
            $trimmed = ltrim(substr($trimmed, strlen($m[0])));
        }

        return $trimmed;
    }

    /**
     * @param  array<string, array{hasDefault: bool, defaultPhp: string}>  $aware
     */
    private function compileAwarePhp(array $aware): string
    {
        $lines = [];

        foreach ($aware as $name => $meta) {
            $varKey = var_export($name, true);
            $default = $meta['hasDefault'] ? $meta['defaultPhp'] : 'null';

            $lines[] = sprintf(
                'if (! array_key_exists(%s, $__data)) { $__data[%s] = $__perfBlade->aware(%s, %s); }',
                $varKey,
                $varKey,
                $varKey,
                $default,
            );
        }

        return implode("\n", $lines)."\n";
    }

    private function compileSafeGlobals(string $source, string $compiled): string
    {
        $lines = [];
        $haystack = $source."\n".$compiled;

        if (str_contains($haystack, '$app')) {
            $lines[] = "if (! in_array('app', \$__propKeys, true) && ! isset(\$app)) { \$app = \$__perfBlade->app(); }";
        }

        if (str_contains($haystack, '$errors') || str_contains($source, '@error')) {
            $lines[] = "if (! in_array('errors', \$__propKeys, true) && ! isset(\$errors)) { \$errors = \$__perfBlade->errors(); }";
        }

        if (str_contains($haystack, '$__livewire') || str_contains($source, '@entangle') || str_contains($source, '@this')) {
            $lines[] = "if (! isset(\$__livewire)) { \$__livewire = \$__env->shared('__livewire'); }";
        }

        if (str_contains($source, '@this')) {
            $lines[] = 'if (! isset($_instance)) { $_instance = $__livewire ?? null; }';
        }

        if (str_contains($compiled, '$__blaze')) {
            $lines[] = "if (! isset(\$__blaze)) { \$__blaze = \$__env->shared('__blaze') ?? (class_exists('Livewire\\\\Blaze\\\\Runtime\\\\BlazeRuntime') && \$__perfBlade->app()->bound('Livewire\\\\Blaze\\\\Runtime\\\\BlazeRuntime') ? \$__perfBlade->app()->make('Livewire\\\\Blaze\\\\Runtime\\\\BlazeRuntime') : null); }";
        }

        return $lines === [] ? '' : implode("\n", $lines)."\n";
    }

    private static function compileUnblazeBlocks(string $source): string
    {
        $source = preg_replace_callback(
            '/@unblaze\s*\((.*?)\)/s',
            static fn (array $m): string => '<?php $__perfScopeStack[] = $scope ?? null; $scope = (static fn (array $scope = []): array => $scope)('.$m[1].'); ?>',
            $source,
        ) ?? $source;

        $source = preg_replace(
            '/@unblaze(?![\w(])/',
            '<?php $__perfScopeStack[] = $scope ?? null; $scope = []; ?>',
            $source,
        ) ?? $source;

        return preg_replace(
            '/@endunblaze\b/',
            '<?php $scope = array_pop($__perfScopeStack); ?>',
            $source,
        ) ?? $source;
    }
}
