<?php

namespace ICanBoogie\ActiveRecord\Config;

use SensitiveParameter;

use function preg_replace;

final readonly class ConnectionDefinition
{
    public const DEFAULT_CHARSET_AND_COLLATE = "utf8mb4/unicode_ci";

    public const DEFAULT_TIMEZONE = '+00:00';

    /**
     * @param array{
     *     id: non-empty-string,
     *     dsn: non-empty-string,
     *     username: ?non-empty-string,
     *     password: ?non-empty-string,
     *     table_name_prefix: ?non-empty-string,
     *     charset_and_collate: non-empty-string,
     *     time_zone: non-empty-string,
     * } $an_array
     */
    public static function __set_state(array $an_array): self
    {
        return new self(...$an_array);
    }

    /**
     * @param non-empty-string $id
     * @param non-empty-string $dsn
     * @param non-empty-string|null $username
     * @param non-empty-string|null $password
     * @param non-empty-string|null $table_name_prefix
     * @param non-empty-string $charset_and_collate
     * @param non-empty-string $time_zone
     */
    public function __construct(
        public string $id,
        public string $dsn,
        #[SensitiveParameter]
        public ?string $username = null,
        #[SensitiveParameter]
        public ?string $password = null,
        public ?string $table_name_prefix = null,
        public string $charset_and_collate = self::DEFAULT_CHARSET_AND_COLLATE,
        public string $time_zone = self::DEFAULT_TIMEZONE,
    ) {
    }

    /**
     * Masks the credentials in `var_dump()` and `print_r()`. `var_export()` keeps them, for {@see __set_state()}.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'dsn' => self::mask_dsn($this->dsn),
            'username' => $this->username === null ? null : '*****',
            'password' => $this->password === null ? null : '*****',
            'table_name_prefix' => $this->table_name_prefix,
            'charset_and_collate' => $this->charset_and_collate,
            'time_zone' => $this->time_zone,
        ];
    }

    private static function mask_dsn(string $dsn): string
    {
        $dsn = preg_replace(
            '/(?<=^|[:;\s])(password\s*=\s*)(?:\'(?:\\\\.|[^\'])*\'|"(?:\\\\.|[^"])*"|[^;\s]+)/i',
            '$1*****',
            $dsn,
        ) ?? $dsn;

        return preg_replace(
            '#(://[^:@/\s]+:)[^@/\s]+(@)#',
            '$1*****$2',
            $dsn,
        ) ?? $dsn;
    }
}
