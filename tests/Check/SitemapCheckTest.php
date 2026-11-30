<?php

declare(strict_types=1);

namespace Tadpole\OhDear\Tests\Check;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Content\Sitemap\Service\SitemapExporterInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Tadpole\OhDear\Check\HealthCheck;
use Tadpole\OhDear\Check\SitemapCheck;
use Tadpole\OhDear\Enum\HealthStatus;

class SitemapCheckTest extends TestCase
{
    private const SALES_CHANNEL = '98432def39fc4624b33213a56b8c944d';
    private const GERMAN = '2fbb5fe2e29a4d70aa5854ce7ce3e20b';
    private const ENGLISH = '0ad0a2b1a12e4f5c9b1e3d4f5a6b7c8d';

    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem(new InMemoryFilesystemAdapter());
    }

    /**
     * @param list<array<string, string>> $expectedSitemaps
     */
    private function createCheck(
        int $strategy,
        array $expectedSitemaps = [],
        int|string|false $runInterval = 86400
    ): SitemapCheck {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')
            ->with(self::stringContains('FROM scheduled_task'), ['name' => 'shopware.sitemap_generate'])
            ->willReturn($runInterval);
        $connection->method('fetchAllAssociative')
            ->with(self::stringContains('sc.active = 1'))
            ->willReturn($expectedSitemaps);

        $config = $this->createMock(SystemConfigService::class);
        $config->method('getInt')
            ->with('core.sitemap.sitemapRefreshStrategy')
            ->willReturn($strategy);

        return new SitemapCheck($connection, $config, $this->filesystem);
    }

    /**
     * @return array<string, string>
     */
    private static function sitemap(string $languageId, string $language): array
    {
        return [
            'sales_channel_id' => self::SALES_CHANNEL,
            'language_id' => $languageId,
            'sales_channel' => 'Storefront',
            'language' => $language,
        ];
    }

    private function writeSitemap(string $languageId, int $minutesAgo): void
    {
        $path = \sprintf(
            'sitemap/salesChannel-%s-%s/%s-sitemap-1.xml.gz',
            self::SALES_CHANNEL,
            $languageId,
            self::SALES_CHANNEL
        );
        // the extra 30 seconds keep the floored minute value stable while the test runs
        $this->filesystem->write($path, 'gz', ['timestamp' => time() - $minutesAgo * 60 - 30]);
    }

    public function testImplementsHealthCheck(): void
    {
        self::assertContains(HealthCheck::class, class_implements(SitemapCheck::class));
    }

    public function testLiveStrategyIsSkipped(): void
    {
        $struct = $this->createCheck(SitemapExporterInterface::STRATEGY_LIVE)->getHealthCheckStruct();

        self::assertSame('SitemapOverdue', $struct->getName());
        self::assertSame('Sitemap generation overdue', $struct->getLabel());
        self::assertSame(HealthStatus::SKIPPED, $struct->getStatus());
        self::assertSame('Live sitemap', $struct->getShortSummary());
    }

    public function testFreshSitemapsAreOk(): void
    {
        $this->writeSitemap(self::GERMAN, 60);
        $this->writeSitemap(self::ENGLISH, 60 * 25);

        $struct = $this->createCheck(SitemapExporterInterface::STRATEGY_SCHEDULED_TASK, [
            self::sitemap(self::GERMAN, 'Deutsch'),
            self::sitemap(self::ENGLISH, 'English'),
        ])->getHealthCheckStruct();

        self::assertSame(HealthStatus::OK, $struct->getStatus());
        self::assertSame('All 2 sitemaps are up to date.', $struct->getNotificationMessage());
        self::assertSame([
            'Sitemaps checked' => 2,
            'Refresh interval in min' => 1440,
            'Sitemaps overdue' => '',
        ], $struct->getMeta());
    }

    public function testOutdatedAndMissingSitemapsFail(): void
    {
        // daily interval + 2 h grace = 26 h; 26 h 15 min is 15 min overdue
        $this->writeSitemap(self::GERMAN, 60 * 26 + 15);

        $struct = $this->createCheck(SitemapExporterInterface::STRATEGY_SCHEDULED_TASK, [
            self::sitemap(self::GERMAN, 'Deutsch'),
            self::sitemap(self::ENGLISH, 'English'),
        ])->getHealthCheckStruct();

        self::assertSame(HealthStatus::FAILED, $struct->getStatus());
        self::assertSame(
            '2 sitemap(s) are missing or outdated: Storefront (Deutsch), Storefront (English). '
            . 'Check that scheduled tasks and the message queue are running.',
            $struct->getNotificationMessage()
        );
        self::assertSame('2 sitemap(s) outdated', $struct->getShortSummary());
        self::assertSame(
            "Storefront (Deutsch): overdue 15 min\nStorefront (English): missing",
            $struct->getMeta()['Sitemaps overdue']
        );
    }

    public function testUsesTheConfiguredTaskInterval(): void
    {
        $this->writeSitemap(self::GERMAN, 60 * 4);

        $struct = $this->createCheck(
            SitemapExporterInterface::STRATEGY_SCHEDULED_TASK,
            [self::sitemap(self::GERMAN, 'Deutsch')],
            '3600'
        )->getHealthCheckStruct();

        self::assertSame(HealthStatus::FAILED, $struct->getStatus());
        self::assertSame(60, $struct->getMeta()['Refresh interval in min']);
        self::assertSame('Storefront (Deutsch): overdue 60 min', $struct->getMeta()['Sitemaps overdue']);
    }

    public function testFallsBackToTheDefaultIntervalWithoutTaskRow(): void
    {
        $struct = $this->createCheck(SitemapExporterInterface::STRATEGY_SCHEDULED_TASK, [], false)
            ->getHealthCheckStruct();

        self::assertSame(HealthStatus::OK, $struct->getStatus());
        self::assertSame(1440, $struct->getMeta()['Refresh interval in min']);
    }

    public function testManualStrategyHintsAtTheCronjob(): void
    {
        $struct = $this->createCheck(SitemapExporterInterface::STRATEGY_MANUAL, [
            self::sitemap(self::GERMAN, 'Deutsch'),
        ])->getHealthCheckStruct();

        self::assertSame(HealthStatus::FAILED, $struct->getStatus());
        self::assertStringEndsWith(
            'The refresh strategy is "manual": make sure a cronjob runs bin/console sitemap:generate.',
            $struct->getNotificationMessage()
        );
    }
}
