<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Blade;

use Illuminate\View\Compilers\BladeCompiler as LaravelBladeCompiler;

/**
 * Blade precompiler that transforms `<x-...>` anonymous component tags using
 * three progressive strategies:
 *
 * 1. Compile-time Folding (`fold: true`) — static HTML + dynamic pass-through
 *    attributes/slots + `@unblaze` islands + automatic dependency tracking.
 * 2. Bounded Request Memoization (`memo: true`) — caches repeated renders in memory
 *    for both self-closing components AND components with static slots.
 * 3. Compiled PHP Function (`compile: true`, default) — skips Blade's View/Factory
 *    pipeline and invokes an OPcache-cached PHP function directly.
 */
final class BladeCompiler
{
    private bool $enabled = true;

    private bool $strictFold = false;

    private ?ComponentResolver $resolver = null;

    private ?BladeFolder $folder = null;

    private int $resolverRevision = -1;

    private bool $folderStrictMode = false;

    private bool $folderAutoSafe = false;

    public function __construct(
        private readonly LaravelBladeCompiler $blade,
        private readonly BladeConfig $config,
        private readonly BladeRuntime $runtime,
        private readonly ?FoldManifest $manifest = null,
    ) {}

    public function enable(): void
    {
        $this->enabled = true;
        $this->syncEchoOptimizer();
    }

    public function disable(): void
    {
        $this->enabled = false;
        ParentEchoOptimizer::disable($this->blade);
    }

    /**
     * Synchronize Laravel's native Blade echo format with the current optimizer
     * and `optimize_echoes` state without overriding custom user echo formats.
     */
    public function syncEchoOptimizer(): void
    {
        if ($this->enabled && $this->config->shouldOptimizeEchoes()) {
            ParentEchoOptimizer::enable($this->blade);

            return;
        }

        ParentEchoOptimizer::disable($this->blade);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function strictFold(bool $strict = true): void
    {
        $this->strictFold = $strict;
    }

    public function resetCaches(): void
    {
        $this->resolver?->clearCache();
        $this->resolver = null;
        $this->folder = null;
        $this->resolverRevision = -1;
    }

    public function compile(string $template): string
    {
        if (! $this->enabled) {
            return $template;
        }

        $result = $template;
        $foldedHeader = '';
        $preambleHeader = '';

        if (str_contains($result, '<x-')) {
            $revision = $this->config->revision();
            $autoSafe = $this->config->shouldAutoSafeFold();

            if ($this->resolver === null || $this->resolverRevision !== $revision) {
                $this->resolver = new ComponentResolver($this->blade, $this->config);
                $this->resolverRevision = $revision;
            }

            if ($this->folder === null || $this->folderStrictMode !== $this->strictFold || $this->folderAutoSafe !== $autoSafe) {
                $this->folder = new BladeFolder(
                    blade: $this->blade,
                    runtime: $this->runtime,
                    strict: $this->strictFold,
                    autoSafeFold: $autoSafe,
                    manifest: $this->manifest,
                );
                $this->folderStrictMode = $this->strictFold;
                $this->folderAutoSafe = $autoSafe;
            }

            $isTopLevel = ! $this->runtime->isFolding();
            $canHoist = $isTopLevel
                && ! str_contains($result, 'declare(')
                && preg_match('/<\?php\s+namespace\b/i', $result) !== 1;
            $standardEcho = ParentEchoOptimizer::isStandardEcho($this->blade);
            /** @var array<string, string> $hoistedFns */
            $hoistedFns = [];

            if ($isTopLevel) {
                $this->manifest?->resetRecorded();
            }

            $this->resolver->beginCompilePass();

            try {
                $result = $this->transform($result, $this->resolver, $this->folder, 0, [], $canHoist, $standardEcho, $hoistedFns);
            } finally {
                $this->resolver->endCompilePass();
            }

            if ($canHoist && $hoistedFns !== []) {
                $usedFns = array_filter(
                    $hoistedFns,
                    static fn (string $path, string $fn): bool => str_contains($result, $fn),
                    ARRAY_FILTER_USE_BOTH,
                );
                $preambleHeader = BladeCallEmitter::compilePreamble($usedFns);
            }

            if ($isTopLevel && $this->manifest !== null) {
                $foldedHeader = FoldManifest::compileHeader($this->manifest->flushRecorded());
            }
        }

        if ($this->config->shouldMinifyWhitespace()) {
            $result = BladeWhitespaceCompactor::compact($result);
        }

        return $foldedHeader.$preambleHeader.$result;
    }

    /**
     * @param  array<string, true>  $activeFns
     * @param  array<string, string>  $hoistedFns
     */
    private function transform(
        string $template,
        ComponentResolver $resolver,
        BladeFolder $folder,
        int $depth,
        array $activeFns,
        bool $canHoist,
        bool $standardEcho,
        array &$hoistedFns,
    ): string {
        if ($depth > 16 || ! str_contains($template, '<x-')) {
            return $template;
        }

        $tags = BladeTagParser::parseTopLevel($template);

        if ($tags === []) {
            return $template;
        }

        $out = '';
        $cursor = 0;

        foreach ($tags as $tag) {
            $out .= substr($template, $cursor, $tag->startOffset - $cursor);

            $replacement = $this->compileTag($tag, $resolver, $folder, $depth, $activeFns, $canHoist, $standardEcho, $hoistedFns);

            if ($replacement === null) {
                $original = substr($template, $tag->startOffset, $tag->endOffset - $tag->startOffset);
                $out .= $original;
            } else {
                $out .= $replacement;
            }

            $cursor = $tag->endOffset;
        }

        $out .= substr($template, $cursor);

        return $out;
    }

    /**
     * @param  array<string, true>  $activeFns
     * @param  array<string, string>  $hoistedFns
     */
    private function compileTag(
        ComponentTag $tag,
        ComponentResolver $resolver,
        BladeFolder $folder,
        int $depth,
        array $activeFns,
        bool $canHoist,
        bool $standardEcho,
        array &$hoistedFns,
    ): ?string {
        if ($tag->hasRawPhpAttributes || $tag->hasConditionalSlots) {
            return null;
        }

        $path = $resolver->resolvePath($tag->name);

        if ($path === null) {
            return null;
        }

        $strategy = $resolver->strategyFor($path);

        if ($strategy === null) {
            return null;
        }

        $fn = BladeWrapper::functionName($path);
        $isNestedSelf = isset($activeFns[$fn]);
        $childActiveFns = $activeFns;
        $childActiveFns[$fn] = true;

        // Detect `@aware` descendants BEFORE nested slots are compiled to PHP calls.
        $hasAwareDescendants = ! $tag->selfClosing
            && ($strategy['fold'] || $strategy['isLeaf'])
            && $resolver->hasAwareDescendant($tag);

        // Recursively optimize any nested `<x-...>` inside slots before folding/compiling.
        $compiledTag = $this->compileNestedSlots($tag, $resolver, $folder, $depth + 1, $childActiveFns, $canHoist, $standardEcho, $hoistedFns);

        // Strategy 1: Compile-time folding (explicit `fold: true` OR auto-promoted
        // 100%-static call of a pure `memo: true` component — 0 ms runtime, 0 memo RAM!).
        $shouldTryFold = $strategy['fold'] || (
            $strategy['memo']
            && $this->config->shouldPromoteStaticMemoToFold()
            && $strategy['isPure']
            && $compiledTag->hasOnlyStaticInputs()
        );

        if ($shouldTryFold) {
            $folded = $folder->fold(
                tag: $compiledTag,
                path: $path,
                source: $strategy['source'],
                parsed: $strategy['parsed'],
                safe: $strategy['safe'],
                unsafe: $strategy['unsafe'],
                hasAwareDescendants: $hasAwareDescendants,
                standardEcho: $standardEcho,
            );

            if ($folded !== null) {
                return $folded;
            }
        }

        $needsAwareStack = ! $strategy['isLeaf']
            || $hasAwareDescendants
            || (! $tag->selfClosing && self::slotsMayContainDynamicInclude($compiledTag, array_keys($this->blade->getCustomDirectives())));

        if ($canHoist) {
            $hoistedFns[$fn] = $path;
        }

        // Strategy 2: Bounded request (or opt-in worker-persistent) memoization.
        if ($strategy['memo'] && ($compiledTag->selfClosing || $compiledTag->hasStaticSlotsOnly())) {
            $persistent = $this->config->shouldUsePersistentMemo() && $strategy['isPure'];

            return BladeCallEmitter::emitMemoized($compiledTag, $path, $fn, $needsAwareStack, $strategy['usesThis'], $persistent, $isNestedSelf, $canHoist, $standardEcho);
        }

        // Strategy 3: Direct compiled PHP function invocation. Without an aware stack, bound
        // non-prop attributes are sanitized at the call site and no `$__boundKeys` is passed.
        $callSiteAttrs = $needsAwareStack ? null : CallSiteSanitization::attributesPhp($compiledTag, $strategy['parsed'], $strategy['source']);

        return BladeCallEmitter::emitFunctionCall($compiledTag, $path, 'compiled', $needsAwareStack, $strategy['usesThis'], $isNestedSelf, $fn, $callSiteAttrs, $callSiteAttrs !== null ? '[]' : null, $canHoist, $standardEcho);
    }

    /**
     * @param  list<string>  $customDirectives
     */
    private static function slotsMayContainDynamicInclude(ComponentTag $tag, array $customDirectives = []): bool
    {
        if (self::containsDynamicInclude($tag->defaultSlot, $customDirectives)) {
            return true;
        }

        foreach ($tag->namedSlots as $slotData) {
            if (self::containsDynamicInclude($slotData['body'], $customDirectives)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $customDirectives
     */
    private static function containsDynamicInclude(string $body, array $customDirectives = []): bool
    {
        if (str_contains($body, '@include')
            || str_contains($body, 'view(')
            || str_contains($body, '<livewire:')
            || str_contains($body, '@livewire')
            || str_contains($body, '<x-')
            || preg_match('/<[a-zA-Z][\w-]*:/', $body) === 1) {
            return true;
        }

        if ($customDirectives !== [] && str_contains($body, '@')) {
            foreach ($customDirectives as $directive) {
                if ($directive !== ''
                    && ! in_array($directive, ['perf', 'blaze', 'unblaze', 'endunblaze', 'perfSpeculationRules', 'bladeSpeculationRules'], true)
                    && str_contains($body, '@'.$directive)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, true>  $activeFns
     * @param  array<string, string>  $hoistedFns
     */
    private function compileNestedSlots(
        ComponentTag $tag,
        ComponentResolver $resolver,
        BladeFolder $folder,
        int $depth,
        array $activeFns,
        bool $canHoist,
        bool $standardEcho,
        array &$hoistedFns,
    ): ComponentTag {
        if ($tag->selfClosing) {
            return $tag;
        }

        $defaultSlot = $this->transform($tag->defaultSlot, $resolver, $folder, $depth, $activeFns, $canHoist, $standardEcho, $hoistedFns);
        $namedSlots = [];

        foreach ($tag->namedSlots as $slotName => $slotData) {
            $namedSlots[$slotName] = [
                'body' => $this->transform($slotData['body'], $resolver, $folder, $depth, $activeFns, $canHoist, $standardEcho, $hoistedFns),
                'attributes' => $slotData['attributes'],
            ];
        }

        return new ComponentTag(
            name: $tag->name,
            startOffset: $tag->startOffset,
            endOffset: $tag->endOffset,
            selfClosing: false,
            attributes: $tag->attributes,
            defaultSlot: $defaultSlot,
            namedSlots: $namedSlots,
            hasRawPhpAttributes: $tag->hasRawPhpAttributes,
            hasConditionalSlots: $tag->hasConditionalSlots,
        );
    }
}
