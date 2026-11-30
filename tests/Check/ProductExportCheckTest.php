<?php

declare(strict_types=1);

namespace Tadpole\OhDear\Tests\Check;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Tadpole\OhDear\Check\HealthCheck;
use Tadpole\OhDear\Check\ProductExportCheck;
use Tadpole\OhDear\Enum\HealthStatus;

class ProductExportCheckTest extends TestCase
{
    private ?string $capturedSql = null;

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function createCheck(array $rows): ProductExportCheck
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('fetchAllAssociative')
            ->willReturnCallback(function (string $sql) use ($rows) {
                $this->capturedSql = $sql;

                return $rows;
            });

        return new ProductExportCheck($connection);
    }

    /**
     * Datetime as Shopware stores it: UTC, "Y-m-d H:i:s.v". The extra 30 seconds keep the floored minute
     * value stable while the test runs.
     */
    private static function utcMinutesAgo(int $minutes): string
    {
        return gmdate('Y-m-d H:i:s.000', time() - $minutes * 60 - 30);
    }

    /**
     * @return array<string, mixed>
     */
    private static function export(
        string $fileName,
        ?string $generatedAt,
        int $intervalInSeconds,
        ?string $createdAt = null
    ): array
    {
        return [
            'file_name' => $fileName,
            'generated_at' => $generatedAt,
            'created_at' => $createdAt ?? self::utcMinutesAgo(60 * 24 * 30),
            'interval' => (string) $intervalInSeconds,
        ];
    }

    public function testImplementsHealthCheck(): void
    {
        self::assertContains(HealthCheck::class, class_implements(ProductExportCheck::class));
    }

    public function testOnlyQueriesExportsTheScheduledTaskGenerates(): void
    {
        $this->createCheck([])->getHealthCheckStruct();

        self::assertNotNull($this->capturedSql);
        self::assertStringContainsString('pe.generate_by_cronjob = 1', $this->capturedSql);
        self::assertStringContainsString('pe.paused_schedule', $this->capturedSql);
        self::assertStringContainsString('sc.active = 1', $this->capturedSql);
        self::assertStringContainsString('storefront.active = 1', $this->capturedSql);
    }

    public function testNoExportsIsOk(): void
    {
        $struct = $this->createCheck([])->getHealthCheckStruct();

        self::assertSame('ProductExportOverdue', $struct->getName());
        self::assertSame('Product exports overdue', $struct->getLabel());
        self::assertSame(HealthStatus::OK, $struct->getStatus());
        self::assertSame('All 0 scheduled product exports were generated on time.', $struct->getNotificationMessage());
        self::assertSame(['Product exports checked' => 0, 'Product exports overdue' => ''], $struct->getMeta());
    }

    public function testExportWithinIntervalAndGracePeriodIsOk(): void
    {
        // interval 1 h + 2 h grace: generated 2 h 59 min ago is still fine
        $struct = $this->createCheck([
            self::export('google.xml', self::utcMinutesAgo(179), 3600),
        ])->getHealthCheckStruct();

        self::assertSame(HealthStatus::OK, $struct->getStatus());
        self::assertSame('Product exports up to date', $struct->getShortSummary());
        self::assertSame(1, $struct->getMeta()['Product exports checked']);
    }

    public function testExportOlderThanIntervalPlusGracePeriodFails(): void
    {
        $struct = $this->createCheck([
            self::export('fresh.xml', self::utcMinutesAgo(10), 3600),
            self::export('google.xml', self::utcMinutesAgo(200), 3600),
            self::export('idealo.csv', self::utcMinutesAgo(60 * 24 + 125), 86400),
        ])->getHealthCheckStruct();

        self::assertSame(HealthStatus::FAILED, $struct->getStatus());
        self::assertSame(
            '2 product export(s) were not generated in time, the oldest is overdue by 20 min: google.xml, idealo.csv',
            $struct->getNotificationMessage()
        );
        self::assertSame('2 export(s) overdue', $struct->getShortSummary());
        self::assertSame([
            'Product exports checked' => 3,
            'Product exports overdue' => "google.xml (20 min)\nidealo.csv (5 min)",
        ], $struct->getMeta());
    }

    public function testNeverGeneratedExportCountsFromCreation(): void
    {
        $struct = $this->createCheck([
            self::export('new.xml', null, 3600, self::utcMinutesAgo(30)),
            self::export('stuck.xml', null, 3600, self::utcMinutesAgo(300)),
        ])->getHealthCheckStruct();

        self::assertSame(HealthStatus::FAILED, $struct->getStatus());
        self::assertSame('stuck.xml (120 min)', $struct->getMeta()['Product exports overdue']);
    }

    public function testGeneratedAtIsReadAsUtcRegardlessOfPhpTimezone(): void
    {
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Kiritimati'); // UTC+14

        try {
            $struct = $this->createCheck([
                self::export('google.xml', self::utcMinutesAgo(10), 3600),
            ])->getHealthCheckStruct();
        } finally {
            date_default_timezone_set($timezone);
        }

        self::assertSame(HealthStatus::OK, $struct->getStatus());
    }
}
