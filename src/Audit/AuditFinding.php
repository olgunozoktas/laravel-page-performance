<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Audit;

/**
 * One static audit finding produced by `perf:audit` (pure PHP or optional Rust binary).
 */
final readonly class AuditFinding
{
    public function __construct(
        public string $file,
        public int $line,
        public string $rule,
        public string $category,
        public string $severity,
        public string $message,
        public string $snippet,
    ) {}

    public function location(): string
    {
        return sprintf('%s:%d', $this->file, $this->line);
    }

    /**
     * @return array{file: string, line: int, rule: string, category: string, severity: string, message: string, snippet: string}
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'line' => $this->line,
            'rule' => $this->rule,
            'category' => $this->category,
            'severity' => $this->severity,
            'message' => $this->message,
            'snippet' => $this->snippet,
        ];
    }
}
