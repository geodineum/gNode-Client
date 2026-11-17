<?php
declare(strict_types=1);

namespace gCore\gNode\Money;

use gCore\gNode\gNodeClient;
use gCore\gNode\Exception\MoneyException;

/**
 * MoneyClient - exact decimal arithmetic, performed by the gNode daemon
 *
 * Every operation here is a round trip. That is the design, not a compromise:
 * the daemon is the one process in the constellation that links an exact,
 * deterministic, zero-float decimal library (g_math), and PHP on this estate
 * has neither bcmath nor gmp, so a division performed locally would be a
 * float. One authority for the rounding rules, reached over the wire every
 * service already speaks.
 *
 * The replies are the provider's wire shape already: hand `lines()` output
 * straight to the payment API. Nothing in PHP re-formats an amount, because
 * re-formatting is where a width or a separator drifts.
 *
 * Three refusals are deliberate:
 * - the topology fallback is never allowed to answer a money command, because
 *   a fallback's job is to guess plausibly and money must fail closed;
 * - a null reply is an error, not an empty result;
 * - nothing is cached, because a tie policy or a rate can change between
 *   calls and a stale cent is worse than a round trip.
 *
 * @package gCore\gNode\Money
 */
final class MoneyClient
{
    /** @var gNodeClient */
    private $client;

    public function __construct(gNodeClient $client)
    {
        $this->client = $client;
    }

    /**
     * Canonicalise one amount at its currency's precision.
     *
     * The command that keeps the currency-width table in one place: a caller
     * never needs to know that EUR has two decimals and JPY none, and so never
     * hardcodes a division by 100.
     *
     * @param string   $currency 3-letter uppercase ISO 4217 code
     * @param string   $value    Exact decimal string; pass null to use $minor
     * @param int|null $minor    Integer minor units; mutually exclusive with $value
     * @return array<string,mixed> currency, exponent, value, minor
     * @throws MoneyException
     * @api
     */
    public function parse(string $currency, ?string $value = null, ?int $minor = null): array
    {
        if (($value === null) === ($minor === null)) {
            throw new MoneyException('money_parse needs exactly one of value or minor');
        }
        $params = ['currency' => $currency];
        if ($value !== null) {
            $params['value'] = $value;
        } else {
            $params['minor'] = $minor;
        }
        return $this->call('money_parse', $params, ['value', 'minor', 'exponent']);
    }

    /**
     * Reconcile invoice lines exactly.
     *
     *   totalAmount = unitPrice x quantity - discountAmount
     *   vatAmount   = totalAmount x (vatRate / (100 + vatRate))
     *   amount      = sum of every line's totalAmount
     *
     * Each line carries unitPrice (string), quantity (int), vatRate (string) and
     * optionally discountAmount (string) and description (a caller's label, not
     * sent). A field of another type, or any other key, is refused here: the
     * daemon reads a misspelt or numeric optional field as absent, and absent is
     * a 0% rate or no discount.
     *
     * @param string               $currency 3-letter uppercase ISO 4217 code
     * @param array<int,array<string,mixed>> $lines unitPrice, quantity, vatRate, [discountAmount], [description]
     * @param array<string,mixed>  $options  tie (string), strict_rate (bool), expected_amount (string)
     * @return array<string,mixed> currency, exponent, amount, vatAmount, ties, tie_policy, lines
     * @throws MoneyException
     * @api
     */
    public function lines(string $currency, array $lines, array $options = []): array
    {
        $wire = [];
        foreach (array_values($lines) as $i => $line) {
            $wire[] = self::line($i, $line);
        }
        $params = ['currency' => $currency, 'lines' => $wire];
        foreach ($options as $key => $value) {
            $type = self::OPTIONS[$key] ?? null;
            if ($type === null) {
                throw new MoneyException("money_lines option '{$key}' is not one of tie, strict_rate, expected_amount");
            }
            if (gettype($value) !== $type) {
                throw new MoneyException("money_lines option '{$key}' must be " . self::A[$type] . ', got ' . gettype($value));
            }
            $params[$key] = $value;
        }
        return $this->call('money_lines', $params, ['amount', 'vatAmount', 'lines']);
    }

    /**
     * Split an amount by integer weights so the parts sum to it exactly.
     *
     * @param array<int,int|string> $weights non-negative integers (an int or a string of digits), not all zero
     * @return array<string,mixed> currency, amount, parts, exact
     * @throws MoneyException
     * @api
     */
    public function allocate(string $currency, string $amount, array $weights): array
    {
        $wire = [];
        foreach (array_values($weights) as $i => $w) {
            $wire[] = self::weight($i, $w);
        }
        return $this->call('money_allocate', [
            'currency' => $currency,
            'amount' => $amount,
            'weights' => $wire,
        ], ['parts', 'exact']);
    }

    /**
     * Sum exact decimal strings, optionally asserting the total.
     *
     * @param array<int,string> $values
     * @return array<string,mixed> currency, total, count, matches
     * @throws MoneyException
     * @api
     */
    public function sum(string $currency, array $values, ?string $expected = null): array
    {
        $params = ['currency' => $currency, 'values' => array_values($values)];
        if ($expected !== null) {
            $params['expected'] = $expected;
        }
        return $this->call('money_sum', $params, ['total', 'count']);
    }

    /**
     * Convenience for the common question: do these amounts add up to that one?
     *
     * @param array<int,string> $values
     * @throws MoneyException
     * @api
     */
    public function sumMatches(string $currency, array $values, string $expected): bool
    {
        return $this->sum($currency, $values, $expected)['matches'] === true;
    }

    private const LINE_FIELDS = [
        'unitPrice' => 'string',
        'quantity' => 'integer',
        'vatRate' => 'string',
        'discountAmount' => 'string',
    ];
    private const LINE_REQUIRED = ['unitPrice', 'quantity', 'vatRate'];
    private const OPTIONS = ['tie' => 'string', 'strict_rate' => 'boolean', 'expected_amount' => 'string'];
    private const A = ['string' => 'a string', 'integer' => 'an integer', 'boolean' => 'a boolean'];

    /**
     * @param mixed $line
     * @return array<string,mixed>
     * @throws MoneyException
     */
    private static function line(int $i, $line): array
    {
        if (!is_array($line)) {
            throw new MoneyException("money_lines line {$i} must be an array");
        }
        $out = [];
        foreach ($line as $key => $value) {
            if ($key === 'description') {
                if (!is_string($value)) {
                    throw new MoneyException("money_lines line {$i}: description must be a string");
                }
                continue;
            }
            $type = self::LINE_FIELDS[$key] ?? null;
            if ($type === null) {
                throw new MoneyException(
                    "money_lines line {$i}: unknown key '{$key}' (a line has unitPrice, quantity, vatRate, discountAmount, description)"
                );
            }
            if (gettype($value) !== $type) {
                throw new MoneyException(
                    "money_lines line {$i}: {$key} must be " . self::A[$type] . ', got ' . gettype($value)
                );
            }
            $out[$key] = $value;
        }
        foreach (self::LINE_REQUIRED as $key) {
            if (!array_key_exists($key, $out)) {
                throw new MoneyException("money_lines line {$i}: {$key} is required");
            }
        }
        return $out;
    }

    /**
     * @param mixed $w
     * @throws MoneyException
     */
    private static function weight(int $i, $w): int
    {
        if (is_int($w) && $w >= 0) {
            return $w;
        }
        if (is_string($w) && preg_match('/^(?:0|[1-9][0-9]*)$/', $w) === 1) {
            $n = filter_var($w, FILTER_VALIDATE_INT);
            if ($n !== false) {
                return $n;
            }
        }
        throw new MoneyException(
            "money_allocate weight {$i} must be a non-negative integer (an int or a string of digits), got "
            . (is_scalar($w) ? substr(var_export($w, true), 0, 40) : gettype($w))
        );
    }

    /**
     * @param array<string,mixed> $params
     * @param array<int,string>   $expectedKeys
     * @return array<string,mixed>
     * @throws MoneyException
     */
    private function call(string $command, array $params, array $expectedKeys): array
    {
        if ($this->client->isUsingFallback()) {
            throw new MoneyException(
                "{$command} refused: the gNode client is on its topology fallback, which cannot "
                . "compute money. Exact arithmetic has one authority and this is not it."
            );
        }

        try {
            $result = $this->client->executeCommand($command, $params);
        } catch (\Throwable $e) {
            throw new MoneyException("{$command} failed: " . $e->getMessage(), 0, $e);
        }

        if (!is_array($result) || $result === []) {
            throw new MoneyException(
                "{$command} returned no result. The daemon did not answer; no amount was computed."
            );
        }
        foreach ($expectedKeys as $key) {
            if (!array_key_exists($key, $result)) {
                throw new MoneyException(
                    "{$command} returned a reply without '{$key}'. Refusing to treat a partial "
                    . "reply as an amount."
                );
            }
        }
        return $result;
    }
}
