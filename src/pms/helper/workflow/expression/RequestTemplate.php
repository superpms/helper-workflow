<?php

declare(strict_types=1);

namespace pms\helper\workflow\expression;

use InvalidArgumentException;

/** 只替换完整占位符。请求地址、传输选项和响应声明由设计方固定。 */
final class RequestTemplate
{
    /** 校验与执行使用同一遍历规则。JSON 值保留原类型，查询参数和请求头按字符串传输。 */
    public static function bind(array $request, callable $resolve): array
    {
        foreach (['query', 'headers', 'body'] as $part) {
            if (!isset($request[$part])) {
                continue;
            }
            $json = $part === 'body' && $request['body']['type'] === 'json';
            array_walk_recursive($request[$part], static function (&$value) use ($resolve, $json): void {
                if (!is_string($value) || !preg_match('/^\{([^{}\s]+)\}$/D', $value, $matches)) {
                    return;
                }
                $value = $resolve($matches[1]);
                if (!$json) {
                    if (!is_scalar($value)) {
                        throw new InvalidArgumentException("请求参数 {$matches[1]} 须为标量");
                    }
                    $value = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
                }
            });
        }
        return $request;
    }
}
