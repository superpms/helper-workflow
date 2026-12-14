<?php

namespace pms\helper\workflow\expression;

use InvalidArgumentException;

/**
 * 公式文本：{引用路径} 为数值变量，其余只含数字、+ - * /、括号与空白。
 * 计算由调度网关使用 symfony/expression-language 完成。
 */
final class Formula
{
    /**
     * 校验公式文本并返回其中的引用。
     *
     * @param string $formula 公式
     * @return list<Reference> 按出现顺序的引用
     * @throws InvalidArgumentException
     */
    public static function references(string $formula): array
    {
        preg_match_all('/\{([^{}]+)}/', $formula, $matches);
        $rest = preg_replace('/\{[^{}]+}/', ' 0 ', $formula);
        if (trim($formula) === '' || preg_match('/^[0-9+\-*\/().\s]*$/', $rest) !== 1) {
            throw new InvalidArgumentException("公式 {$formula} 只能包含 {引用路径}、数字、+ - * / ( )");
        }
        return array_map(static fn(string $reference) => Reference::parse(trim($reference)), $matches[1]);
    }

    /**
     * 把引用替换为变量名，返回表达式与变量值。
     *
     * @param string $formula 公式
     * @param array $scope 引用取值范围，见 Reference::resolve()
     * @return array{0: string, 1: array<string, int|float>}
     * @throws InvalidArgumentException 引用值不是数值时
     */
    public static function bind(string $formula, array $scope): array
    {
        self::references($formula);
        $values = [];
        $expression = preg_replace_callback('/\{([^{}]+)}/', static function (array $match) use ($scope, &$values): string {
            $value = Reference::parse(trim($match[1]))->resolve($scope);
            if (!is_int($value) && !is_float($value)) {
                throw new InvalidArgumentException("公式变量 {$match[1]} 须为数值");
            }
            $name = 'formula_field_' . count($values);
            $values[$name] = $value;
            return ' ' . $name . ' ';
        }, $formula);
        return [preg_replace('/\s+/', ' ', $expression), $values];
    }
}
