<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Collectives\Command;

use OCA\Collectives\Db\CollectiveMapper;
use OCA\Collectives\Fs\NodeHelper;
use OCA\Collectives\Model\PageInfo;
use OCA\Collectives\Mount\CollectiveFolderManager;
use OCA\Collectives\Trash\PageTrashBackend;
use OCA\Collectives\Trash\PageTrashManager;
use OCP\App\IAppManager;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\InvalidPathException;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\Files\NotPermittedException;
use OCP\Server;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class PageTrashRestore extends Command {
	private ?PageTrashBackend $trashBackend = null;

	public function __construct(
		IAppManager $appManager,
		private readonly CollectiveMapper $collectiveMapper,
		private readonly CollectiveFolderManager $collectiveFolderManager,
		private readonly PageTrashManager $trashManager,
	) {
		parent::__construct();
		if ($appManager->isEnabledForUser('files_trashbin')) {
			$this->trashBackend = Server::get(PageTrashBackend::class);
		}
	}

	protected function configure(): void {
		$this
			->setName('collectives:pages:trashbin:restore')
			->setDescription('Restore a page from the collectives page trashbin.')
			->addArgument('collective_id', InputArgument::REQUIRED, 'ID of the collective')
			->addArgument('page_id', InputArgument::REQUIRED, 'ID of the page')
			->addOption('recursive', 'r', InputOption::VALUE_NONE, 'also restore all trashed pages below the page')
			->addOption('deleted-after', null, InputOption::VALUE_REQUIRED, 'with --recursive, only restore pages below that were deleted at or after this time (e.g. "2026-11-11 08:00 +01:00" or a Unix timestamp)')
			->addOption('deleted-before', null, InputOption::VALUE_REQUIRED, 'with --recursive, only restore pages below that were deleted at or before this time')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'only show what would be restored');
		parent::configure();
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		if (!$this->trashBackend) {
			$output->writeln('<error>files_trashbin is disabled: collectives page trashbin is not available</error>');
			return 1;
		}

		$collectiveId = (int)$input->getArgument('collective_id');
		$pageId = (int)$input->getArgument('page_id');
		$recursive = (bool)$input->getOption('recursive');
		$dryRun = (bool)$input->getOption('dry-run');
		try {
			$deletedAfter = self::parseTime($input->getOption('deleted-after'));
			$deletedBefore = self::parseTime($input->getOption('deleted-before'));
		} catch (\InvalidArgumentException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 1;
		}

		if ($this->collectiveMapper->findByIdAndUser($collectiveId) === null) {
			$output->writeln('<error>Collective not found: ' . $collectiveId . '</error>');
			return 1;
		}

		$rows = $this->trashManager->listTrashForCollectives([$collectiveId]);
		$rowsByFileId = [];
		foreach ($rows as $row) {
			$rowsByFileId[(int)$row['file_id']] = $row;
		}

		$toRestore = [];
		$trashFileId = $this->trashBackend->getTrashItemFileIdForPage($collectiveId, $pageId);
		if ($trashFileId !== null && isset($rowsByFileId[$trashFileId])) {
			$toRestore[] = $rowsByFileId[$trashFileId];
			$prefix = $rowsByFileId[$trashFileId]['original_location'] . '/';
		} else {
			$prefix = $this->getLivePagePrefix($collectiveId, $pageId);
			if ($prefix === null) {
				$output->writeln('<error>Page ' . $pageId . ' not found in collective ' . $collectiveId . ' or its trash. If it was trashed with its parent page, restore the parent page instead.</error>');
				return 1;
			}
			if (!$recursive) {
				$output->writeln('<error>Page ' . $pageId . ' is not in trash</error>');
				return 1;
			}
		}

		if ($recursive && $prefix !== '/') {
			foreach ($rows as $row) {
				// Attachment folders get restored together with their page
				if (str_starts_with((string)$row['original_location'], $prefix)
					&& !str_starts_with((string)$row['name'], '.attachments.')
					&& self::isInTimeRange((int)$row['deleted_time'], $deletedAfter, $deletedBefore)) {
					$toRestore[] = $row;
				}
			}
		}

		if ($toRestore === []) {
			$output->writeln('No trashed pages found below page ' . $pageId);
			return 0;
		}

		// Several trash entries for the same location, e.g. from a sync client that deleted a page,
		// uploaded it again and deleted it again: restoring all of them would create numbered copies.
		[$toRestore, $duplicates] = self::splitDuplicates($toRestore);
		$notRestored = [];
		foreach ($duplicates as $originalLocation => $locationRows) {
			$notRestored[] = (string)$originalLocation;
			$output->writeln('<comment>Skipped ' . $originalLocation . ': ' . count($locationRows) . ' trash entries for this location. Restore the right one by its ID: '
				. implode(', ', array_map(static fn (array $row): string => $row['file_id'] . ' (deleted ' . date('Y-m-d H:i:s', (int)$row['deleted_time']) . ')', $locationRows))
				. '</comment>');
		}

		// Restore parents first, so that children end up inside them
		usort($toRestore, static fn (array $a, array $b): int
			=> substr_count((string)$a['original_location'], '/') <=> substr_count((string)$b['original_location'], '/'));

		$trashIdsByLocation = [];
		foreach ($rows as $row) {
			$trashIdsByLocation[(string)$row['original_location']][] = (int)$row['file_id'];
		}
		$restoringLocations = array_flip(array_map(static fn (array $row): string => (string)$row['original_location'], $toRestore));
		$collectiveFolder = $this->collectiveFolderManager->getFolder($collectiveId);
		$restoredLocations = [];
		$failed = 0;
		foreach ($toRestore as $row) {
			$originalLocation = (string)$row['original_location'];
			// Without its parent, a page would land in the collective root
			if (null !== $parent = self::findAncestor($originalLocation, $notRestored)) {
				$notRestored[] = $originalLocation;
				$output->writeln('<comment>Skipped ' . $originalLocation . ': ' . $parent . ' was not restored</comment>');
				continue;
			}
			$location = self::mapLocation($originalLocation, $restoredLocations);
			$note = '';
			$placeholder = null;
			if ($collectiveFolder->nodeExists($location)) {
				$placeholder = $collectiveFolder->get($location);
				if (!self::isPlaceholder($placeholder)) {
					// Restoring would create a numbered copy next to what is there now
					$notRestored[] = $originalLocation;
					$output->writeln('<comment>Skipped ' . $originalLocation . ': ' . $location . ' exists in the collective. Move it away first to restore this page there.</comment>');
					continue;
				}
				$note = ' (replacing the empty Readme.md that Collectives created)';
			}

			$readmeLocation = $originalLocation . '/' . PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX;
			try {
				$trashNode = $this->trashBackend->getTrashNodeWithoutUser($collectiveId, (int)$row['file_id']);
				$warning = (isset($restoringLocations[$readmeLocation]) ? null : self::readmeWarning($trashNode, $trashIdsByLocation[$readmeLocation] ?? []))
					?? self::mismatchWarning($trashNode);
			} catch (NotFoundException|NotPermittedException) {
				$warning = null;
			}

			if ($dryRun) {
				$parentLocation = dirname($location);
				if ($parentLocation !== '.' && !$collectiveFolder->nodeExists($parentLocation) && !in_array($parentLocation, $restoredLocations, true)) {
					$note = ' (parent folder is missing, would land in the collective root)';
				}
				$restoredLocations[$originalLocation] = $location;
				$output->writeln('Would restore ' . $originalLocation . $note);
				self::writeWarning($output, $warning);
				continue;
			}
			try {
				$placeholder?->delete();
				$restoredLocations[$originalLocation] = $this->trashBackend->restoreItemWithoutUser($collectiveId, (int)$row['file_id'], $location);
				$output->writeln('Restored ' . $originalLocation . ' to ' . $restoredLocations[$originalLocation] . $note);
				self::writeWarning($output, $warning);
			} catch (NotFoundException|NotPermittedException|InvalidPathException $e) {
				$failed++;
				$notRestored[] = $originalLocation;
				$output->writeln('<error>Failed to restore ' . $originalLocation . ': ' . $e->getMessage() . '</error>');
			}
		}

		return $failed === 0 ? 0 : 1;
	}

	/**
	 * Prefix of locations below a page that is not in trash, relative to the collective folder
	 *
	 * Returns `/` for leaf pages, which can't have subpages.
	 */
	private function getLivePagePrefix(int $collectiveId, int $pageId): ?string {
		try {
			$collectiveFolder = $this->collectiveFolderManager->getFolder($collectiveId);
			$file = $collectiveFolder->getFirstNodeById($pageId);
			if (!$file instanceof File) {
				return null;
			}
			if (!NodeHelper::isIndexPage($file)) {
				return '/';
			}
			$path = (string)$collectiveFolder->getRelativePath($file->getParent()->getPath());
			return ltrim($path, '/') === '' ? '' : ltrim($path, '/') . '/';
		} catch (NotFoundException|InvalidPathException) {
			return null;
		}
	}

	/**
	 * Whether a node is an empty `Readme.md`, as Collectives creates for folders without one
	 */
	public static function isPlaceholder(Node $node): bool {
		return $node instanceof File
			&& $node->getName() === PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX
			&& $node->getSize() === 0;
	}

	/**
	 * Warning for a trashed folder page without `Readme.md`, null if it has one or is no folder
	 *
	 * @param list<int> $readmeTrashIds IDs of trash entries for the folder's `Readme.md`
	 */
	public static function readmeWarning(Node $trashNode, array $readmeTrashIds): ?string {
		if (!$trashNode instanceof Folder) {
			return null;
		}
		try {
			$readme = $trashNode->get(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX);
			// In the file cache, but not in storage: the page is listed, but can't be opened
			return $readme->getStorage()->file_exists($readme->getInternalPath())
				? null
				: 'its Readme.md is missing on disk, so the page can\'t be opened. Copy its Readme.md from the file backup to the same path, then run occ files:scan-app-data collectives.';
		} catch (NotFoundException) {
		}
		if ($readmeTrashIds !== []) {
			return 'its Readme.md is in the trash separately. Restore it afterwards by its ID: ' . implode(', ', $readmeTrashIds);
		}
		return 'it has no Readme.md, so Collectives will create an empty one. Take its Readme.md from the file backup.';
	}

	/**
	 * Warning for a trashed page whose file differs from its file cache entry, null if it matches
	 *
	 * When two pages with the same name are deleted in the same second, the second one
	 * overwrites the trash file of the first one. For folders, checks their `Readme.md`.
	 */
	public static function mismatchWarning(Node $trashNode): ?string {
		if ($trashNode instanceof Folder) {
			try {
				$trashNode = $trashNode->get(PageInfo::INDEX_PAGE_TITLE . PageInfo::SUFFIX);
			} catch (NotFoundException) {
				return null;
			}
		}
		if (!$trashNode instanceof File) {
			return null;
		}
		$storage = $trashNode->getStorage();
		$internalPath = $trashNode->getInternalPath();
		$size = $storage->filesize($internalPath);
		if ($size === false) {
			return 'its page file is missing on disk. Take it from the file backup.';
		}
		if ($size !== $trashNode->getSize() || $storage->filemtime($internalPath) !== $trashNode->getMTime()) {
			return 'its page file does not match the database. It may hold the content of another page that was deleted in the same second. Compare it with the file backup.';
		}
		return null;
	}

	private static function writeWarning(OutputInterface $output, ?string $warning): void {
		if ($warning !== null) {
			$output->writeln('<comment>  Warning: ' . $warning . '</comment>');
		}
	}

	/**
	 * Unix timestamp of a time given as text or Unix timestamp, null if none is given
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function parseTime(mixed $time): ?int {
		if ($time === null || $time === '') {
			return null;
		}
		if (is_numeric($time)) {
			return (int)$time;
		}
		$timestamp = strtotime((string)$time);
		if ($timestamp === false) {
			throw new \InvalidArgumentException('Invalid time: ' . $time);
		}
		return $timestamp;
	}

	public static function isInTimeRange(int $time, ?int $after, ?int $before): bool {
		return ($after === null || $time >= $after) && ($before === null || $time <= $before);
	}

	/**
	 * Split trash rows into those with a location of their own and those that share one
	 *
	 * @param list<array> $rows
	 * @return array{0: list<array>, 1: array<string, list<array>>} unique rows, shared rows by location
	 */
	public static function splitDuplicates(array $rows): array {
		$byLocation = [];
		foreach ($rows as $row) {
			$byLocation[(string)$row['original_location']][] = $row;
		}
		$unique = [];
		$duplicates = [];
		foreach ($byLocation as $location => $locationRows) {
			if (count($locationRows) === 1) {
				$unique[] = $locationRows[0];
			} else {
				$duplicates[$location] = $locationRows;
			}
		}
		return [$unique, $duplicates];
	}

	/**
	 * The first of the given locations that contains a location, null if none does
	 *
	 * @param list<string> $ancestors
	 */
	public static function findAncestor(string $location, array $ancestors): ?string {
		foreach ($ancestors as $ancestor) {
			if (str_starts_with($location, $ancestor . '/')) {
				return $ancestor;
			}
		}
		return null;
	}

	/**
	 * Apply the restore location of the closest restored ancestor to a location
	 *
	 * Restored ancestors may have ended up at a different location (e.g. `Page (1)`
	 * because of a name conflict).
	 *
	 * @param array<string, string> $restoredLocations original location => restored location
	 */
	public static function mapLocation(string $location, array $restoredLocations): string {
		$best = '';
		foreach (array_keys($restoredLocations) as $original) {
			if (str_starts_with($location, $original . '/') && strlen($original) > strlen($best)) {
				$best = $original;
			}
		}
		if ($best === '') {
			return $location;
		}
		return $restoredLocations[$best] . substr($location, strlen($best));
	}
}
