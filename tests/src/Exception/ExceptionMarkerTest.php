<?php

declare(strict_types=1);

namespace WaffleTests\Commons\Testing\Exception;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;
use Waffle\Commons\Contracts\Exception\WaffleExceptionInterface;
use Waffle\Commons\Testing\Exception\InvalidJsonException;
use Waffle\Commons\Testing\Exception\MissingServiceException;
use Waffle\Commons\Testing\Exception\UnexpectedRequestException;

/**
 * One root for every framework failure: `catch (WaffleExceptionInterface)` catches these three too.
 */
#[CoversClass(InvalidJsonException::class)]
#[CoversClass(MissingServiceException::class)]
#[CoversClass(UnexpectedRequestException::class)]
final class ExceptionMarkerTest extends TestCase
{
    /** @return iterable<string, array{Throwable}> */
    public static function exceptions(): iterable
    {
        yield 'a body that is not JSON' => [new InvalidJsonException('it is empty.')];
        yield 'a service the kernel lacks' => [new MissingServiceException('App\Clock')];
        yield 'a request without an answer' => [new UnexpectedRequestException('GET', 'https://api.example/')];
    }

    #[DataProvider('exceptions')]
    public function testImplementsTheFrameworksRoot(Throwable $exception): void
    {
        static::assertInstanceOf(WaffleExceptionInterface::class, $exception);
    }
}
