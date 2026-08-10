<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Returns\Api\Http;

use Liberu\Ecommerce\Returns\Exceptions\ReturnNotRefundable;
use Liberu\Ecommerce\Returns\Exceptions\ReturnQuantityExceeded;
use Liberu\Ecommerce\Returns\Exceptions\UnexpectedReturnLine;
use RuntimeException;

/**
 * Telling two opposite refusals apart when they arrive as one class.
 *
 * The module this package presents publishes two exception classes for the two
 * opposite failures a receiving desk sees, which is exactly the design the
 * fleet asked for and it is why `Controller::callAction()` can answer most
 * things with a plain `instanceof`. But two of those classes each still cover
 * conditions that want **different statuses**, and the difference is not
 * cosmetic — it is the difference between telling a client to change its
 * request and telling it to go and get somebody to change the resource:
 *
 * | Condition | Remedy | Status |
 * | --- | --- | --- |
 * | more asked back than the host said was returnable | send fewer | 422 |
 * | more delivered than was authorised | an operator raises the authorisation | 409 |
 * | goods against a return that is not open to them | the return's state refuses it | 409 |
 * | a line this return never named | quarantine it, raise a new request | 422 |
 * | money against a return that has taken delivery of nothing | the state refuses it | 409 |
 * | an amount that is not positive, or in the wrong currency | send a different one | 422 |
 *
 * **The classification asks the module's own message factories**, rather than
 * matching on wording written out again here. Each factory is called with
 * sentinel values, everything up to the last sentinel is discarded, and what
 * remains is the invariant tail of that particular refusal. A message is
 * whichever refusal it ends with.
 *
 * That is deliberately brittle in one specific direction, and the brittleness
 * is the feature: if the module rewords a message, the tails stop matching and
 * **this package's own suite goes red**, which is a build somebody fixes. The
 * alternative — a substring copied into this file — goes quietly wrong instead,
 * and the first party to notice is a client that has been told to retry
 * something that will never succeed.
 *
 * A message that matches nothing falls back to the caller's default. Every
 * caller passes `409`, because three of the six conditions are state refusals
 * and a client that gives up on a state refusal has lost nothing it could have
 * fixed by editing its body.
 */
final class Refusals
{
    /** A string no message contains, so the tail after it is unambiguous. */
    private const MARK = 'ZQXMARKXQZ';

    /** The same, for the factories that interpolate integers. */
    private const NUMBER = 987654321;

    public static function statusFor(RuntimeException $e, int $default = 409): int
    {
        $message = $e->getMessage();

        foreach (self::tails() as $tail => $status) {
            if ($tail !== '' && str_ends_with($message, $tail)) {
                return $status;
            }
        }

        return $default;
    }

    /**
     * Every refusal these classes can state, as its invariant tail.
     *
     * @return array<string, int>
     */
    private static function tails(): array
    {
        $amendable = [
            ReturnQuantityExceeded::overRequested(self::NUMBER, self::NUMBER, self::NUMBER),
            ReturnQuantityExceeded::overApproved(self::NUMBER, self::NUMBER, self::NUMBER),
            ReturnQuantityExceeded::overReceived(self::NUMBER, self::NUMBER, self::NUMBER),
            UnexpectedReturnLine::notOpenToGoods(self::MARK, self::MARK),
            ReturnNotRefundable::nothingReceived(self::MARK, self::MARK),
        ];

        $correctable = [
            ReturnQuantityExceeded::overReturnable(self::NUMBER, self::NUMBER, self::NUMBER),
            ReturnQuantityExceeded::notPositive(self::NUMBER),
            UnexpectedReturnLine::notRequested(self::MARK, self::NUMBER),
            UnexpectedReturnLine::nothingToReturn(),
            UnexpectedReturnLine::nothingToInspect(self::MARK, self::NUMBER),
            ReturnNotRefundable::notPositive(self::NUMBER),
            ReturnNotRefundable::currencyMismatch(self::MARK, self::MARK),
        ];

        $tails = [];

        foreach ($amendable as $probe) {
            $tails[self::tailOf($probe->getMessage())] = 409;
        }

        foreach ($correctable as $probe) {
            $tails[self::tailOf($probe->getMessage())] = 422;
        }

        return $tails;
    }

    /**
     * Everything after the last value the factory interpolated.
     *
     * A refusal with nothing interpolated at all — asking to return nothing is
     * the one — has no sentinel in it, and its whole message is its tail.
     */
    private static function tailOf(string $message): string
    {
        $marked = str_replace((string) self::NUMBER, self::MARK, $message);

        $at = strrpos($marked, self::MARK);

        return $at === false ? $marked : substr($marked, $at + strlen(self::MARK));
    }
}
