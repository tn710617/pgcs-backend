<?php

namespace Tests\Support;

/**
 * 只夠 FakeAuthenticator 用的最小 CBOR 編碼:整數、文字、位元組、map。
 */
class Cbor
{
    public const RAW_EMPTY_MAP = "\xa0";

    /** 標記一段要編成 CBOR byte string 的二進位資料 */
    public static function bytes(string $binary): object
    {
        return (object) ['bytes' => $binary];
    }

    /**
     * @param  array<int, array{0: int|string, 1: mixed}>  $pairs  照順序的鍵值對
     */
    public static function map(array $pairs): string
    {
        $out = self::head(5, count($pairs));
        foreach ($pairs as [$key, $value]) {
            $out .= self::encode($key).self::encode($value);
        }

        return $out;
    }

    private static function encode(mixed $value): string
    {
        if ($value === self::RAW_EMPTY_MAP) {
            return self::RAW_EMPTY_MAP;
        }
        if (is_int($value)) {
            return $value >= 0 ? self::head(0, $value) : self::head(1, -1 - $value);
        }
        if (is_string($value)) {
            return self::head(3, strlen($value)).$value;
        }
        if (is_object($value) && property_exists($value, 'bytes')) {
            return self::head(2, strlen($value->bytes)).$value->bytes;
        }

        throw new \InvalidArgumentException('不支援的 CBOR 值');
    }

    private static function head(int $major, int $length): string
    {
        $m = $major << 5;
        if ($length < 24) {
            return chr($m | $length);
        }
        if ($length < 256) {
            return chr($m | 24).chr($length);
        }
        if ($length < 65536) {
            return chr($m | 25).pack('n', $length);
        }

        return chr($m | 26).pack('N', $length);
    }
}
