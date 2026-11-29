<?php

namespace App\Services\Nginx\Parser;

class Comment
{
    public function __construct(
        public string $text,
        public int $line,
        public int $start,
        public int $end,
    ) {
    }

    public function toArray(): array
    {
        return ['comment' => $this->text, 'line' => $this->line];
    }
}
