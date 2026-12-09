# CORE-006 — Exact integer foundation

Base `255f2771623054b339376f91e42d0a518a606bf6` on integration/next. The PR records the tested head. Scope is A `src/Core/Money/ExactInteger.php`, A `scripts/tests/core-006-exact-integer.php`, and A this handoff.

`ExactInteger::parse(mixed)` accepts canonical ASCII decimal strings in the range −9223372036854775807 through 9223372036854775807. The input type is checked before parsing, including for weak PHP callers. Add and subtract return new values. Compare returns −1, 0 or 1. String conversion and JSON serialization emit the same canonical decimal string. Arithmetic works on digits with small carry and borrow values. Native integer conversion is available only after checking PHP's integer width and maximum.

| Condition | Exception |
| --- | --- |
| Non-string or noncanonical input | `InvalidArgumentException('exact_integer_noncanonical')` |
| Canonical input or arithmetic result outside the range | `OverflowException('exact_integer_out_of_range')` |
| Native conversion on a PHP runtime without the supported 64-bit integer representation | `LogicException('exact_integer_requires_64_bit_php')` |

CORE-001 recorded precision loss above 2^53 in the existing wallet path. This helper is a reusable primitive for a separately authorized integration. Currency units, storage, rounding, balances, refunds and public APIs keep their existing behavior.

## Verification

Run `php scripts/tests/core-006-exact-integer.php`. On the base it exited 255 because the application autoloader could not find the class. With the new file, bootstrap loaded it without a loader change. PHP 8.2.32, 8.3.37 and 8.4.28 each passed 7,846 assertions and lint on both PHP files. Tests cover invalid input including weak scalar calls, both arithmetic bounds, `PHP_INT_MIN`, 2^53+1, immutable operations, string JSON and deterministic property cases using independent bounded native arithmetic. A separate deterministic Python arbitrary-precision oracle verified 2,048 full-range pairs with 6,144 sum, difference and comparison checks on PHP 8.4.28.

`reseller-credit` and `subscription-refunds` passed on MySQL 8.0.46 and MariaDB 11.4.14 with PHP 8.3.37. The trusted target scope verifier and `git diff --check` passed. All executed PHP runtimes were 64-bit. The 32-bit conversion guard was reviewed and remains unexecuted. Rolling back this unreferenced helper needs no data migration or balance reconciliation.
