<?php
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';
require __DIR__ . '/../app/accounts.php';

function expectSame(mixed $expected, callable $check): void
{
    $result = $check();
    if ($expected !== $result) {
        throw new RuntimeException('Unexpected return value');
    }
}

function expectValidationError(callable $check): void
{
    try {
        $check();
    } catch (ApiError $error) {
        if ($error->status === 422) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException('Expected validation to return HTTP 422');
}

$cases = [
    'trim text' => fn() => expectSame('Fateh', fn() => field(['name' => ' Fateh '], 'name', 'Name', 2, 20)),
    'count Unicode characters' => fn() => expectSame('Тест', fn() => field(['name' => 'Тест'], 'name', 'Name', 4, 4)),
    'reject invalid text type' => fn() => expectValidationError(fn() => field(['name' => []], 'name', 'Name', 2, 20)),
    'reject short text' => fn() => expectValidationError(fn() => field(['name' => 'x'], 'name', 'Name', 2, 20)),
    'lowercase email' => fn() => expectSame('demo@example.test', fn() => emailAddress(['email' => 'Demo@Example.test'])),
    'reject invalid email' => fn() => expectValidationError(fn() => emailAddress(['email' => 'not-an-email'])),
    'accept integer in range' => fn() => expectSame(9, fn() => integer('9', 1, 9)),
    'reject integer out of range' => fn() => expectValidationError(fn() => integer(10, 1, 9)),
    'reject boolean integer' => fn() => expectValidationError(fn() => integer(true)),
    'accept matching passwords' => fn() => expectSame('Sample123', fn() => newPassword(['password' => 'Sample123', 'password_confirm' => 'Sample123'])),
    'reject nonmatching passwords' => fn() => expectValidationError(fn() => newPassword(['password' => 'Sample123', 'password_confirm' => 'Sample124'])),
    'reject short password' => fn() => expectValidationError(fn() => newPassword(['password' => 'abc', 'password_confirm' => 'abc'])),
    'reject large password' => fn() => expectValidationError(fn() => submittedPassword(['password' => str_repeat('x', 73)], 'password')),
    'normalize spaced phone' => fn() => expectSame('+70000000001', fn() => normalizePhone('+7 (000) 000-00-01')),
    'normalize Arabic digits' => fn() => expectSame('+70000000001', fn() => normalizePhone('+٧ ٠٠٠ ٠٠٠ ٠٠ ٠١')),
    'reject incomplete phone' => fn() => expectSame(null, fn() => normalizePhone('+700')),
];

$passed = 0;
foreach ($cases as $name => $run) {
    try {
        $run();
        echo "PASS: $name\n";
        $passed++;
    } catch (Throwable $error) {
        fwrite(STDERR, "FAIL: $name: {$error->getMessage()}\n");
    }
}
echo "$passed/" . count($cases) . " passed\n";
exit($passed === count($cases) ? 0 : 1);
