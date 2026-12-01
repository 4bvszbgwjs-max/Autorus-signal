<?php

namespace App\Notifications;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class NotificationTemplates
{
    public const LOCALE = 'regex:/\A[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*\z/';

    private const FIELDS = ['subject' => 'subject', 'shortContent' => 'short_content', 'content' => 'content', 'htmlContent' => 'html_content'];

    public function query(): Builder
    {
        return DB::table('notification_templates');
    }

    public function publish(array $input): int
    {
        $data = Validator::make($input, [
            'code' => 'required|alpha_dash:ascii|max:64',
            'locale' => ['required', 'string', 'max:35', self::LOCALE],
            ...self::contentRules(),
        ])->validate();
        if (! collect(array_intersect_key($data, self::FIELDS))->contains(fn ($value) => filled($value))) {
            throw ValidationException::withMessages(['content' => 'Заполните хотя бы одно поле шаблона.']);
        }

        return DB::transaction(function () use ($data): int {
            $code = $data['code'];
            $locale = strtolower($data['locale']);
            DB::selectOne('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['signal:template:'.$code.':'.$locale], false);
            $latest = $this->query()->where('code', $code)->where('locale', $locale)->max('version');
            $version = (int) $latest + 1;
            $row = ['code' => $code, 'locale' => $locale, 'version' => $version, 'created_at' => now()];
            foreach (self::FIELDS as $name => $column) {
                $row[$column] = $data[$name] ?? null;
            }
            $this->query()->insert($row);

            return $version;
        }, 3);
    }

    public function find(string $code, string $locale, ?int $version): object
    {
        return $this->query()->where('code', $code)->where('locale', $locale)
            ->when($version !== null, fn (Builder $query) => $query->where('version', $version))
            ->orderByDesc('version')->first()
            ?? throw ValidationException::withMessages(['templateCode' => 'The requested template and locale were not found.']);
    }

    public function render(object $template, array $metadata, array $input): array
    {
        $rendered = [];
        foreach (self::FIELDS as $field => $column) {
            if (array_key_exists($field, $input) || $template->{$column} === null) {
                continue;
            }
            $rendered[$field] = $this->renderField($template->{$column}, $metadata, $field);
        }

        return Validator::make($rendered, self::contentRules())->validate() + [
            'templateVersion' => $template->version,
            'templateLocale' => $template->locale,
        ];
    }

    private function renderField(string $source, array $metadata, string $field): string
    {
        $limit = MaxContentBytes::LIMIT;
        $output = '';
        $offset = 0;
        while (preg_match('/\{\{\s*([A-Za-z_][A-Za-z0-9_.-]*)\s*\}\}/', $source, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            [$placeholder, $position] = $match[0];
            $path = $match[1][0];
            $value = data_get($metadata, $path);
            if (! is_scalar($value)) {
                throw ValidationException::withMessages(['metadata' => 'Missing or invalid template variable: '.$path]);
            }

            $literalLength = $position - $offset;
            $value = (string) $value;
            $this->checkLength(strlen($output) + $literalLength + strlen($value), $limit, $field);
            if ($field === 'htmlContent') {
                $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                $this->checkLength(strlen($output) + $literalLength + strlen($value), $limit, $field);
            }
            $output .= substr($source, $offset, $literalLength).$value;
            $offset = $position + strlen($placeholder);
        }

        $this->checkLength(strlen($output) + strlen($source) - $offset, $limit, $field);

        return $output.substr($source, $offset);
    }

    private function checkLength(int $length, int $limit, string $field): void
    {
        if ($length > $limit) {
            throw ValidationException::withMessages([$field => 'The rendered field may not exceed 256 KiB.']);
        }
    }

    private static function contentRules(): array
    {
        return [
            'subject' => 'nullable|string|max:200',
            'shortContent' => 'nullable|string|max:200',
            'content' => ['nullable', 'string', new MaxContentBytes],
            'htmlContent' => ['nullable', 'string', new MaxContentBytes],
        ];
    }
}
