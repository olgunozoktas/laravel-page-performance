<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\Support\Str;
use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Throwable;

/**
 * Compile-time HTML folder for pure anonymous Blade components.
 *
 * Evaluates a component ONCE during view compilation and emits static HTML
 * directly into the parent template (zero runtime component overhead).
 * Supports:
 * - Dynamic pass-through attributes and dynamic slots via {@see FoldPlaceholderEngine}.
 * - Selective `safe: [...]` / `unsafe: [...]` declarations (`*`, `slot`, `attributes`,
 *   named slots, and prop names) plus optional static {@see FoldSafePropAnalyzer} inference.
 * - `@unblaze(scope: [...]) ... @endunblaze` dynamic islands (including dynamic props in scope).
 * - `@verbatim ... @endverbatim` preservation so client-side mustache templates survive folding.
 * - Automatic dependency recording via {@see FoldManifest} and 15+ unsafe state guards via
 *   {@see FoldSafetyChecker}.
 */
final class BladeFolder
{
    private const string UNBLAZE_MARKER_PREFIX = '<!--__PERF_UNBLAZE_';

    private const string UNBLAZE_MARKER_SUFFIX = '__-->';

    private const string VERBATIM_MARKER_PREFIX = '<!--__PERF_VERBATIM_';

    private const string VERBATIM_MARKER_SUFFIX = '__-->';

    private ?BladeWrapper $wrapper = null;

    /** @var array<string, list<string>> */
    private array $unsafeReasonsCache = [];

    /** @var array<string, list<string>> */
    private array $safePropsCache = [];

    public function __construct(
        private readonly LaravelBladeCompiler $blade,
        private readonly BladeRuntime $runtime,
        private readonly bool $strict = false,
        private readonly bool $autoSafeFold = false,
        private readonly ?FoldManifest $manifest = null,
    ) {}

    /**
     * Attempt to fold `$tag` into static HTML (with reversible dynamic placeholders
     * and `@unblaze` PHP islands).
     *
     * Returns null when the call cannot be folded safely (so the caller falls
     * back to the compiled PHP function). Throws {@see UnsafeFoldException}
     * when `$strict` is true and the component source fails safety validation.
     *
     * @param  list<string>  $safe
     * @param  list<string>  $unsafe
     */
    public function fold(
        ComponentTag $tag,
        string $path,
        string $source,
        DirectiveParser $parsed,
        array $safe = [],
        array $unsafe = [],
        bool $hasAwareDescendants = false,
        bool $standardEcho = true,
    ): ?string {
        $customDirectives = array_keys($this->blade->getCustomDirectives());
        $sourceKey = hash('xxh128', $source."\0".implode(',', $customDirectives));
        $reasons = $this->unsafeReasonsCache[$sourceKey] ??= FoldSafetyChecker::unsafeFoldReasons($source, $customDirectives);

        if ($reasons !== []) {
            if ($this->strict) {
                throw UnsafeFoldException::forComponent($path, $reasons);
            }

            return null;
        }

        if (! $this->canFoldCall($tag, $source, $sourceKey, $parsed, $safe, $unsafe)) {
            return null;
        }

        // Preserve `@verbatim` and `@unblaze` blocks before compile-time rendering.
        [$foldSource, $verbatimBlocks] = $this->extractVerbatimBlocks($source);
        [$foldSource, $unblazeBlocks] = $this->extractUnblazeBlocks($foldSource);

        $engine = new FoldPlaceholderEngine;

        try {
            $rendered = $this->renderWithPlaceholders($foldSource, $path, $tag, $engine);
        } catch (Throwable $error) {
            if ($this->strict) {
                throw new UnsafeFoldException(
                    sprintf('Failed to fold component [%s]: %s', $path, $error->getMessage()),
                    previous: $error,
                );
            }

            return null;
        }

        $restored = $this->restoreUnblazeBlocks($rendered, $unblazeBlocks);
        $restored = $engine->restore($restored, $tag, $hasAwareDescendants, $standardEcho, $parsed->props);
        $restored = $this->restoreVerbatimBlocks($restored, $verbatimBlocks);

        $this->manifest?->recordFolded($tag->name, $path);

        if ($this->runtime->profiler() !== null) {
            $this->runtime->profiler()->recordFolded();
        }

        return $restored;
    }

    /**
     * @param  list<string>  $safe
     * @param  list<string>  $unsafe
     */
    private function canFoldCall(
        ComponentTag $tag,
        string $source,
        string $sourceKey,
        DirectiveParser $parsed,
        array $safe,
        array $unsafe,
    ): bool {
        if ($tag->hasConditionalSlots || $tag->hasRawPhpAttributes) {
            return false;
        }

        // Components using @aware depend on parent runtime state unless explicitly forced with safe: ['*'].
        if ($parsed->aware !== [] && ! in_array('*', $safe, true)) {
            return false;
        }

        // Dynamic slot attributes cannot be reconstructed safely at compile time.
        foreach ($tag->namedSlots as $slot) {
            foreach ($slot['attributes'] as $slotAttr) {
                if ($slotAttr['bound'] || $slotAttr['short'] || $slotAttr['rawAttr'] || ComponentTag::containsDynamicBlade($slotAttr['value'])) {
                    return false;
                }
            }
        }

        $dynamicAttributes = [];

        foreach ($tag->attributes as $attr) {
            if ($attr['rawAttr']) {
                return false;
            }

            $isDynamic = $attr['bound'] || $attr['short'] || ComponentTag::containsDynamicBlade($attr['value']);

            if ($isDynamic) {
                if ($attr['name'] === 'attributes') {
                    return false;
                }

                $dynamicAttributes[] = $attr;
            }
        }

        if (in_array('*', $safe, true)) {
            return true;
        }

        $hasAnySlot = $tag->hasAnySlotContent();

        if (in_array('*', $unsafe, true) && ($dynamicAttributes !== [] || $hasAnySlot)) {
            return false;
        }

        if (in_array('slot', $unsafe, true)) {
            if (isset($tag->namedSlots['slot']) || trim($tag->defaultSlot) !== '') {
                return false;
            }
        }

        $propNames = array_keys($parsed->props);
        $awareNames = array_keys($parsed->aware);

        $unsafeSet = array_merge($propNames, $awareNames, $unsafe);

        if (in_array('attributes', $unsafe, true)) {
            foreach ($tag->attributes as $attr) {
                $camel = Str::camel($attr['name']);

                if (! in_array($attr['name'], $propNames, true) && ! in_array($camel, $propNames, true)) {
                    $unsafeSet[] = $attr['name'];
                    $unsafeSet[] = $camel;
                }
            }
        }

        // Apply auto-safe inference only for props not explicitly listed in `unsafe`.
        $effectiveSafe = $safe;

        if ($this->autoSafeFold && $parsed->props !== []) {
            $inferred = $this->safePropsCache[$sourceKey] ??= FoldSafePropAnalyzer::safeProps($source, $parsed->props);

            foreach ($inferred as $inferredProp) {
                if (! in_array($inferredProp, $unsafe, true) && ! in_array(Str::kebab($inferredProp), $unsafe, true)) {
                    $effectiveSafe[] = $inferredProp;
                }
            }
        }

        $safeLookup = [];

        foreach ($effectiveSafe as $safeName) {
            $safeLookup[$safeName] = true;
            $safeLookup[Str::camel($safeName)] = true;
            $safeLookup[Str::kebab($safeName)] = true;
        }

        $unsafeLookup = [];

        foreach ($unsafeSet as $name) {
            if (isset($safeLookup[$name]) || isset($safeLookup[Str::camel($name)])) {
                continue;
            }

            $unsafeLookup[$name] = true;
            $unsafeLookup[Str::camel($name)] = true;
            $unsafeLookup[Str::kebab($name)] = true;
        }

        foreach ($dynamicAttributes as $attr) {
            if (isset($unsafeLookup[$attr['name']]) || isset($unsafeLookup[Str::camel($attr['name'])])) {
                return false;
            }
        }

        foreach (array_keys($tag->namedSlots) as $slotName) {
            if (isset($unsafeLookup[$slotName]) || isset($unsafeLookup[Str::camel($slotName)])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function extractVerbatimBlocks(string $source): array
    {
        if (! str_contains($source, '@verbatim')) {
            return [$source, []];
        }

        $blocks = [];
        $index = 0;

        $replaced = preg_replace_callback(
            '/@verbatim\b.*?@endverbatim\b/s',
            static function (array $m) use (&$blocks, &$index): string {
                $id = $index++;
                $blocks[$id] = $m[0];

                return self::VERBATIM_MARKER_PREFIX.$id.self::VERBATIM_MARKER_SUFFIX;
            },
            $source,
        ) ?? $source;

        return [$replaced, $blocks];
    }

    /**
     * @param  array<int, string>  $blocks
     */
    private function restoreVerbatimBlocks(string $html, array $blocks): string
    {
        if ($blocks === []) {
            return $html;
        }

        foreach ($blocks as $id => $rawVerbatim) {
            $html = str_replace(
                self::VERBATIM_MARKER_PREFIX.$id.self::VERBATIM_MARKER_SUFFIX,
                $rawVerbatim,
                $html,
            );
        }

        return $html;
    }

    /**
     * @return array{0: string, 1: array<int, string>}
     */
    private function extractUnblazeBlocks(string $source): array
    {
        if (! str_contains($source, '@unblaze')) {
            return [$source, []];
        }

        $blocks = [];
        $index = 0;

        $replaced = preg_replace_callback(
            '/@unblaze(?:\s*\((.*?)\))?(.*?)@endunblaze\b/s',
            static function (array $m) use (&$blocks, &$index): string {
                $id = $index++;
                $scopeExpr = trim($m[1]);
                $blocks[$id] = $m[2];

                $scopePhp = $scopeExpr === ''
                    ? '[]'
                    : '(static fn (array $scope = []): array => $scope)('.$scopeExpr.')';

                return sprintf(
                    '<?php echo %s . %d . \':\' . base64_encode(json_encode(%s, JSON_THROW_ON_ERROR)) . %s; ?>',
                    var_export(self::UNBLAZE_MARKER_PREFIX, true),
                    $id,
                    $scopePhp,
                    var_export(self::UNBLAZE_MARKER_SUFFIX, true),
                );
            },
            $source,
        ) ?? $source;

        return [$replaced, $blocks];
    }

    private function renderWithPlaceholders(
        string $source,
        string $path,
        ComponentTag $tag,
        FoldPlaceholderEngine $engine,
    ): string {
        $functionName = '__perf_fold_'.hash('xxh128', $path.'|'.$source);

        if (! function_exists($functionName)) {
            $this->wrapper ??= new BladeWrapper($this->blade);
            $php = $this->wrapper->wrap($source, $path, folding: true, customFunctionName: $functionName);
            $code = preg_replace('/^\s*<\?php\b/', '', $php) ?? $php;
            eval($code);
        }

        [$data, $attributes, $slots] = $engine->prepareInputs($tag);

        $previousFolding = $this->runtime->isFolding();
        $this->runtime->setFolding(true);

        ob_start();

        try {
            if (! is_callable($functionName)) {
                throw new UnsafeFoldException(sprintf('Compiled fold function [%s] is not callable.', $functionName));
            }

            $functionName($this->runtime, $data, $attributes, $slots, null);

            return (string) ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();

            throw $e;
        } finally {
            $this->runtime->setFolding($previousFolding);
        }
    }

    /**
     * @param  array<int, string>  $blocks
     */
    private function restoreUnblazeBlocks(string $html, array $blocks): string
    {
        if ($blocks === []) {
            return $html;
        }

        $pattern = '/'.preg_quote(self::UNBLAZE_MARKER_PREFIX, '/').'(\d+):([A-Za-z0-9+\/=]+)'.preg_quote(self::UNBLAZE_MARKER_SUFFIX, '/').'/';

        return preg_replace_callback(
            $pattern,
            static function (array $m) use ($blocks): string {
                $id = (int) $m[1];
                $rawBody = $blocks[$id] ?? '';
                $decoded = base64_decode($m[2], true);
                /** @var array<string, mixed> $scope */
                $scope = is_string($decoded) ? (json_decode($decoded, true) ?? []) : [];

                return sprintf(
                    '<?php $__perfScopeStack[] = $scope ?? null; $scope = %s; ?>%s<?php $scope = array_pop($__perfScopeStack); ?>',
                    var_export($scope, true),
                    $rawBody,
                );
            },
            $html,
        ) ?? $html;
    }
}
