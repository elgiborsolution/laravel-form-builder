<?php

namespace ESolution\DataSources\Tests\Unit\Services;

use ESolution\DataSources\Models\ImportConfig;
use ESolution\DataSources\Services\Import\ImportRecordProcessor;
use ESolution\DataSources\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use ReflectionClass;

class ImportRecordProcessorDecimalParameterTest extends TestCase
{
    private function resolve(string $type, mixed $value): array
    {
        $processor = (new ReflectionClass(ImportRecordProcessor::class))->newInstanceWithoutConstructor();
        $config = new ImportConfig(['custom_parameters' => [['name' => 'amount', 'type' => $type]]]);

        return (new \ReflectionMethod(ImportRecordProcessor::class, 'resolveCustomParameters'))
            ->invoke($processor, $config, new Request(['amount' => $value]));
    }

    public function test_decimal_parameter_keeps_every_digit_as_string(): void
    {
        $this->assertSame('123456789012345.678901', $this->resolve('decimal', '123456789012345.678901')['amount']);
        $this->assertSame('-0.10', $this->resolve('decimal', '-0.10')['amount']);
        $this->assertSame('42', $this->resolve('decimal', 42)['amount']);
    }

    public function test_decimal_parameter_rejects_non_plain_numbers(): void
    {
        foreach (['abc', '1e5', '1,000.50', '0x1A', '.5'] as $bad) {
            try {
                $this->resolve('decimal', $bad);
                $this->fail("accepted {$bad}");
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('amount', $e->errors());
            }
        }
    }

    public function test_float_parameter_is_still_cast_to_float(): void
    {
        $this->assertSame(1.5, $this->resolve('float', '1.5')['amount']);
    }
}
