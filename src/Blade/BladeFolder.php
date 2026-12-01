<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;
use Illuminate\View\ComponentSlot;
use Throwable;

/**
 * Compile-time static HTML folder for pure anonymous Blade components.
 *
 * Evaluates a component ONCE during view compilation and emits static HTML
 * directly into the parent template (zero runtime component overhead).
 * Supports `@unblaze(scope: [...]) ... @endunblaze` dynamic islands and
 * guards against unsafe global/session/auth/time/random state via
 * {@see FoldSafetyChecker}.
 */
final readonly class BladeFolder
{
    private const string UNBLAZE_MARKER_PREFIX = '<!--__PERF_UNBLAZE_';

    private const string UNBLAZE_MARKER_SUFFIX = '__-->';

    public function __construct(
        private LaravelBladeCompiler $blade,
        private BladeRuntime $runtime,
        private bool $strict = false,
    ) {}

    /**
     * Attempt to fold `$tag` into static HTML (with optional `@unblaze` PHP islands).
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
    ): ?string {
        $reasons = FoldSafetyChecker::unsafeFoldReasons($source);

        if ($reasons !== []) {
            if ($this->strict) {
                throw UnsafeFoldException::forComponent($path, $reasons);
            }

            return null;
        }

        if (! $this->canFoldCall($tag, $parsed, $safe, $unsafe)) {
            return null;
        }

        // Preserve `@unblaze` islands before compile-time rendering.
        [$foldSource, $unblazeBlocks] = $this->extractUnblazeBlocks($source);

        try {
            $rendered = $this->renderStatic($foldSource, $path, $tag);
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

        if ($this->runtime->profiler() !== null) {
            $this->runtime->profiler()->recordFolded();
        }

        return $restored;
    }

    /**
     * @param  list<string>  $safe
     * @param  list<string>  $unsafe
     */
    private function canFoldCall(ComponentTag $tag, DirectiveParser $parsed, array $safe, array $unsafe): bool
    {
        // Components using @aware depend on parent runtime state and cannot fold statically.
        if ($parsed->aware !== []) {
            return false;
        }

        if ($tag->hasRawPhpAttributes) {
            return false;
        }

        // Every attribute must be static (or declared safe and not unsafe).
        foreach ($tag->attributes as $attr) {
            if ($attr['rawAttr']) {
                return false;
            }

            $isDynamic = $attr['bound'] || $attr['short'] || ComponentTag::containsDynamicBlade($attr['value']);

            if ($isDynamic) {
                if (in_array($attr['name'], $unsafe, true) || in_array('*', $unsafe, true)) {
                    return false;
                }

                // Dynamic attributes cannot be evaluated at compile time without runtime PHP values.
                return false;
            }
        }

        // Slot bodies must be static HTML (no nested dynamic Blade or uncompiled <x-...> tags).
        if (ComponentTag::containsDynamicBlade($tag->defaultSlot) || str_contains($tag->defaultSlot, '<x-')) {
            return false;
        }

        foreach ($tag->namedSlots as $slot) {
            if (ComponentTag::containsDynamicBlade($slot['body']) || str_contains($slot['body'], '<x-')) {
                return false;
            }

            foreach ($slot['attributes'] as $slotAttr) {
                if ($slotAttr['bound'] || $slotAttr['short'] || $slotAttr['rawAttr'] || ComponentTag::containsDynamicBlade($slotAttr['value'])) {
                    return false;
                }
            }
        }

        return true;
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

    private function renderStatic(string $source, string $path, ComponentTag $tag): string
    {
        $wrapper = new BladeWrapper($this->blade);
        $functionName = '__perf_fold_'.hash('xxh128', $path.'|'.$source);
        $php = $wrapper->wrap($source, $path, folding: true, customFunctionName: $functionName);

        // Strip leading `<?php` so we can evaluate the isolated compile-time function safely.
        $code = preg_replace('/^\s*<\?php\b/', '', $php) ?? $php;

        if (! function_exists($functionName)) {
            eval($code);
        }

        $attributes = [];

        foreach ($tag->attributes as $attr) {
            $attributes[$attr['name']] = $attr['boolean'] ? true : $attr['value'];
        }

        $slots = [
            'slot' => new ComponentSlot($tag->defaultSlot),
        ];

        foreach ($tag->namedSlots as $slotName => $slotData) {
            $slotAttrs = [];

            foreach ($slotData['attributes'] as $slotAttr) {
                $slotAttrs[$slotAttr['name']] = $slotAttr['boolean'] ? true : $slotAttr['value'];
            }

            $slots[$slotName] = new ComponentSlot($slotData['body'], $slotAttrs);
        }

        ob_start();

        try {
            if (! is_callable($functionName)) {
                throw new UnsafeFoldException(sprintf('Compiled fold function [%s] is not callable.', $functionName));
            }

            $functionName($this->runtime, [], $attributes, $slots, null);

            return (string) ob_get_clean();
        } catch (Throwable $e) {
            ob_end_clean();

            throw $e;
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
