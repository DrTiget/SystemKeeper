<?php

namespace Tests\Unit;

use App\Services\Ssh\SshConnector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SensitiveParameter;

class SshConnectorSecretsTest extends TestCase
{
    public static function methods(): array
    {
        return [['exec'], ['stream'], ['execWithStdin']];
    }

    /** stdin несёт пароли БД — он не должен попадать в трассировки исключений и логи. */
    #[DataProvider('methods')]
    public function test_stdin_is_hidden_from_stack_traces(string $method): void
    {
        $param = collect((new ReflectionMethod(SshConnector::class, $method))->getParameters())
            ->firstWhere('name', 'stdin');

        $this->assertNotEmpty($param->getAttributes(SensitiveParameter::class));
    }
}
