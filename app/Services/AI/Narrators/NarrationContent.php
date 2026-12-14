<?php

declare(strict_types=1);

namespace App\Services\AI\Narrators;

use Illuminate\Support\Str;
use JsonException;

final readonly class NarrationContent
{
    /**
     * @param  list<array{anchor: string, text: string, value: string|null, delta: string|null}>|null  $claims
     */
    public function __construct(
        public ?string $title,
        public string $body,
        public ?array $claims = null,
        public ?string $caption = null,
    ) {
    }

    public static function fromStored(?string $content): ?self
    {
        if ($content === null) {
            return null;
        }

        try {
            $decoded = json_decode($content, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new self(null, $content);
        }

        if (is_array($decoded) && is_string($decoded['body'] ?? null)) {
            return new self(
                self::nonBlank($decoded['title'] ?? null),
                $decoded['body'],
                self::claimsFrom($decoded['claims'] ?? null),
                self::nonBlank($decoded['caption'] ?? null),
            );
        }

        return new self(null, $content);
    }

    /** The text with bold taken off every span that holds a number, which carries its own emphasis. */
    public static function unboldNumbers(string $text): string
    {
        return (string) preg_replace_callback(
            '/\*\*([^*]+)\*\*/',
            fn (array $match): string => preg_match('/\d/', $match[1]) === 1 ? $match[1] : $match[0],
            $text,
        );
    }

    public function toStored(): string
    {
        $title = $this->title === null ? null : HeadlineCase::lower(self::unboldNumbers($this->title));
        $stored = ['title' => $title, 'body' => self::unboldNumbers($this->body)];
        if ($this->claims !== null) {
            $stored['claims'] = $this->claims;
        }
        if ($this->caption !== null) {
            $stored['caption'] = $this->caption;
        }

        return json_encode($stored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function plainText(): string
    {
        return $this->title === null ? $this->body : $this->title."\n\n".$this->body;
    }

    public function opener(int $words = 10): string
    {
        return $this->title ?? Str::words($this->body, $words, '');
    }

    public function headline(): string
    {
        $title = trim($this->title ?? '');
        if ($title !== '') {
            return $title;
        }

        $body = trim($this->body);
        $masked = (string) preg_replace_callback('/\[[^\]]*\]\([^)]*\)|\*\*.+?\*\*/', fn (array $span): string => str_repeat('x', strlen($span[0])), $body);
        $sentence = preg_match('/[.!?]["\'”’)]*(?=\s|$)/u', $masked, $end, PREG_OFFSET_CAPTURE) === 1
            ? substr($body, 0, $end[0][1] + strlen($end[0][0]))
            : $body;

        return (string) preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $sentence);
    }

    public function shareLine(): string
    {
        $caption = trim($this->caption ?? '');

        return $caption !== '' ? $caption : $this->headline();
    }

    private static function nonBlank(mixed $text): ?string
    {
        return is_string($text) && trim($text) !== '' ? $text : null;
    }

    /** @return list<array{anchor: string, text: string, value: string|null, delta: string|null}>|null */
    private static function claimsFrom(mixed $claims): ?array
    {
        if (! is_array($claims) || ! array_is_list($claims)) {
            return null;
        }

        $read = [];
        foreach ($claims as $claim) {
            if (! is_array($claim) || ! is_string($claim['anchor'] ?? null) || ! is_string($claim['text'] ?? null)) {
                continue;
            }

            $read[] = [
                'anchor' => $claim['anchor'],
                'text' => $claim['text'],
                'value' => is_string($claim['value'] ?? null) ? $claim['value'] : null,
                'delta' => is_string($claim['delta'] ?? null) ? $claim['delta'] : null,
            ];
        }

        return $read;
    }
}
