<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Unit\Command;

use OCA\Collectives\Command\PageTrashRestore;
use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Trash\PageTrashManager;
use OCP\App\IAppManager;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class PageTrashRestoreTest extends TestCase {
	public static function mapLocationProvider(): array {
		return [
			'nothing restored' => ['Parent/Child.md', [], 'Parent/Child.md'],
			'parent at original location' => ['Parent/Child.md', ['Parent' => 'Parent'], 'Parent/Child.md'],
			'parent renamed' => ['Parent/Child.md', ['Parent' => 'Parent (1)'], 'Parent (1)/Child.md'],
			'parent moved to root' => ['A/Parent/Child.md', ['A/Parent' => 'Parent'], 'Parent/Child.md'],
			'closest ancestor wins' => ['A/B/C.md', ['A' => 'A (1)', 'A/B' => 'B (2)'], 'B (2)/C.md'],
			'sibling with common prefix' => ['Parent2/Child.md', ['Parent' => 'Parent (1)'], 'Parent2/Child.md'],
			'same location' => ['Parent', ['Parent' => 'Parent (1)'], 'Parent'],
		];
	}

	/**
	 * @dataProvider mapLocationProvider
	 */
	public function testMapLocation(string $location, array $restoredLocations, string $expected): void {
		self::assertEquals($expected, PageTrashRestore::mapLocation($location, $restoredLocations));
	}

	public function testParseTime(): void {
		self::assertNull(PageTrashRestore::parseTime(null));
		self::assertNull(PageTrashRestore::parseTime(''));
		self::assertSame(1700000000, PageTrashRestore::parseTime('1700000000'));
		self::assertSame(1700000000, PageTrashRestore::parseTime('2023-11-14 22:13:20 +00:00'));
	}

	public function testParseTimeInvalid(): void {
		$this->expectException(\InvalidArgumentException::class);
		PageTrashRestore::parseTime('not a time');
	}

	public static function timeRangeProvider(): array {
		return [
			'no range' => [100, null, null, true],
			'at start' => [100, 100, null, true],
			'before start' => [99, 100, null, false],
			'at end' => [200, null, 200, true],
			'after end' => [201, null, 200, false],
			'inside' => [150, 100, 200, true],
		];
	}

	/**
	 * @dataProvider timeRangeProvider
	 */
	public function testIsInTimeRange(int $time, ?int $after, ?int $before, bool $expected): void {
		self::assertSame($expected, PageTrashRestore::isInTimeRange($time, $after, $before));
	}

	public function testTrashbinDisabled(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->with('files_trashbin')->willReturn(false);
		$command = new PageTrashRestore(
			$appManager,
			$this->createMock(CollectiveMapper::class),
			$this->createMock(CollectiveFolderManager::class),
			$this->createMock(PageTrashManager::class),
		);

		$tester = new CommandTester($command);
		self::assertSame(1, $tester->execute(['collective_id' => '1', 'page_id' => '2']));
		self::assertStringContainsString('files_trashbin is disabled', $tester->getDisplay());
	}
}
