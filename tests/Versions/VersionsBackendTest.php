<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GroupFolders\Tests\Versions;

use OCA\GroupFolders\Folder\FolderDefinition;
use OCA\GroupFolders\Mount\GroupFolderStorage;
use OCA\GroupFolders\Mount\GroupMountPoint;
use OCA\GroupFolders\Mount\MountProvider;
use OCA\GroupFolders\Versions\GroupVersion;
use OCA\GroupFolders\Versions\GroupVersionsMapper;
use OCA\GroupFolders\Versions\VersionsBackend;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Files\Cache\ICache;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\IPropagator;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\IRootFolder;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Mount\IMountPoint;
use OCP\Files\Storage\IStorage;
use OCP\Files\Storage\IStorageFactory;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class VersionsBackendTest extends TestCase {
	private GroupVersionsMapper&MockObject $groupVersionsMapper;
	private IMimeTypeLoader&MockObject $mimeTypeLoader;
	private IRootFolder&MockObject $rootFolder;
	private IMountManager&MockObject $mountManager;
	private IUserSession&MockObject $userSession;
	private VersionsBackend $backend;

	private Folder $versionsFolder;
	private Folder $fileVersionsFolder;
	private IMountPoint $mountPoint;
	private IUser $user;
	private GroupMountPoint&MockObject $groupMountPoint;
	private FolderDefinition $folderDefinition;

	protected function setUp(): void {
		parent::setUp();

		$this->groupVersionsMapper = $this->createMock(GroupVersionsMapper::class);
		$this->mimeTypeLoader = $this->createMock(IMimeTypeLoader::class);
		$this->mimeTypeLoader->method('getId')->willReturn(7);
		$this->mimeTypeLoader->method('getMimetypeById')->willReturn('text/plain');
		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->mountManager = $this->createMock(IMountManager::class);
		$this->userSession = $this->createMock(IUserSession::class);

		$this->backend = new VersionsBackend(
			$this->rootFolder,
			$this->createMock(MountProvider::class),
			$this->createMock(LoggerInterface::class),
			$this->groupVersionsMapper,
			$this->mimeTypeLoader,
			$this->userSession,
			$this->mountManager,
			$this->createMock(IStorageFactory::class),
			$this->createMock(IEventDispatcher::class),
		);

		$this->user = $this->createMock(IUser::class);
		$this->user->method('getUID')->willReturn('alice');

		$this->folderDefinition = new FolderDefinition(
			id: 1,
			mountPoint: 'tf',
			quota: -3,
			acl: true,
			aclDefaultNoPermission: false,
			storageId: 11,
			rootId: 22,
			options: [],
		);

		$mountPointPath = '/alice/files_versions/groupfolders/1';
		$this->mountPoint = $this->createMock(IMountPoint::class);
		$this->mountPoint->method('getMountPoint')->willReturn($mountPointPath);
		$this->mountManager->method('find')->with($mountPointPath)->willReturn($this->mountPoint);

		$this->versionsFolder = $this->createMock(Folder::class);
		$this->fileVersionsFolder = $this->createMock(Folder::class);
		$this->versionsFolder->method('get')->with('1001')->willReturn($this->fileVersionsFolder);
		$this->rootFolder->method('get')->with($mountPointPath)->willReturn($this->versionsFolder);

		$this->groupMountPoint = $this->createMock(GroupMountPoint::class);
		$this->groupMountPoint->method('getFolder')->willReturn($this->folderDefinition);
		$this->groupMountPoint->method('getInternalPath')->willReturnCallback(fn (string $path): string => $path);
	}

	private function fileInfo(int $mtime): File&MockObject {
		$storage = $this->createMock(IStorage::class);
		$storage->method('instanceOfStorage')->willReturnCallback(fn (string $class): bool => $class === GroupFolderStorage::class);

		$file = $this->createMock(File::class);
		$file->method('getId')->willReturn(1001);
		$file->method('getMtime')->willReturn($mtime);
		$file->method('getSize')->willReturn(100);
		$file->method('getMimetype')->willReturn('text/plain');
		$file->method('getName')->willReturn('doc.txt');
		$file->method('getPath')->willReturn('/tf/doc.txt');
		$file->method('getMountPoint')->willReturn($this->groupMountPoint);
		$file->method('getStorage')->willReturn($storage);
		return $file;
	}

	public function testRollbackPropagatesRestoreToParents(): void {
		$now = 1_700_000_000;
		$this->userSession->method('getUser')->willReturn($this->user);

		$sourceFile = $this->fileInfo($now);
		$sourceFile->method('getPermissions')->willReturn(\OCP\Constants::PERMISSION_UPDATE);
		$sourceFile->method('getInternalPath')->willReturn('doc.txt');

		$versionCacheEntry = $this->createMock(ICacheEntry::class);
		$versionCacheEntry->method('getSize')->willReturn(50);

		$versionCache = $this->createMock(ICache::class);
		$versionCache->method('get')->with('versions/1001/1699999000')->willReturn($versionCacheEntry);

		$versionStorage = $this->createMock(IStorage::class);
		$versionStorage->method('getCache')->willReturn($versionCache);

		$versionMountPoint = $this->createMock(IMountPoint::class);
		$versionMountPoint->method('getStorage')->willReturn($versionStorage);

		$versionFile = $this->createMock(File::class);
		$versionFile->method('getMountPoint')->willReturn($versionMountPoint);
		$versionFile->method('getInternalPath')->willReturn('versions/1001/1699999000');

		$currentCacheEntry = $this->createMock(ICacheEntry::class);
		$currentCacheEntry->method('getSize')->willReturn(100);

		$targetCache = $this->createMock(ICache::class);
		$targetCache->method('get')->with('doc.txt')->willReturn($currentCacheEntry);
		$targetCache->expects($this->once())
			->method('copyFromCache')
			->with($versionCache, $versionCacheEntry, 'doc.txt');

		$propagator = $this->createMock(IPropagator::class);
		$propagator->expects($this->once())
			->method('propagateChange')
			->with('doc.txt', $this->greaterThan(0), 50 - 100);

		$targetStorage = $this->createMock(IStorage::class);
		$targetStorage->method('getCache')->willReturn($targetCache);
		$targetStorage->expects($this->once())
			->method('copyFromStorage')
			->with($versionStorage, 'versions/1001/1699999000', 'doc.txt')
			->willReturn(true);
		$targetStorage->method('getPropagator')->willReturn($propagator);
		$this->groupMountPoint->method('getStorage')->willReturn($targetStorage);

		$version = new GroupVersion(
			timestamp: 1699999000,
			revisionId: 1699999000,
			name: 'doc.txt',
			size: 50,
			mimetype: 'text/plain',
			path: '/tf/doc.txt',
			sourceFileInfo: $sourceFile,
			backend: $this->backend,
			user: $this->user,
			metadata: [],
			versionFile: $versionFile,
			folder: $this->folderDefinition,
			currentVersion: false,
		);

		$backend = $this->getMockBuilder(VersionsBackend::class)
			->setConstructorArgs([
				$this->rootFolder,
				$this->createMock(MountProvider::class),
				$this->createMock(LoggerInterface::class),
				$this->groupVersionsMapper,
				$this->mimeTypeLoader,
				$this->userSession,
				$this->mountManager,
				$this->createMock(IStorageFactory::class),
				$this->createMock(IEventDispatcher::class),
			])
			->onlyMethods(['createVersion'])
			->getMock();
		$backend->expects($this->once())->method('createVersion');

		$backend->rollback($version);
	}

	public function testRollbackPropagatesFullSizeWhenTargetCacheMisses(): void {
		$now = 1_700_000_000;
		$this->userSession->method('getUser')->willReturn($this->user);

		$sourceFile = $this->fileInfo($now);
		$sourceFile->method('getPermissions')->willReturn(\OCP\Constants::PERMISSION_UPDATE);
		$sourceFile->method('getInternalPath')->willReturn('doc.txt');

		$versionCacheEntry = $this->createMock(ICacheEntry::class);
		$versionCacheEntry->method('getSize')->willReturn(50);

		$versionCache = $this->createMock(ICache::class);
		$versionCache->method('get')->with('versions/1001/1699999000')->willReturn($versionCacheEntry);

		$versionStorage = $this->createMock(IStorage::class);
		$versionStorage->method('getCache')->willReturn($versionCache);

		$versionMountPoint = $this->createMock(IMountPoint::class);
		$versionMountPoint->method('getStorage')->willReturn($versionStorage);

		$versionFile = $this->createMock(File::class);
		$versionFile->method('getMountPoint')->willReturn($versionMountPoint);
		$versionFile->method('getInternalPath')->willReturn('versions/1001/1699999000');

		// ICache::get returns false on miss — the target row being absent is
		// the real-world case (concurrently deleted, cache not yet populated)
		$targetCache = $this->createMock(ICache::class);
		$targetCache->method('get')->with('doc.txt')->willReturn(false);

		$propagator = $this->createMock(IPropagator::class);
		$propagator->expects($this->once())
			->method('propagateChange')
			->with('doc.txt', $this->greaterThan(0), 50 - 0);

		$targetStorage = $this->createMock(IStorage::class);
		$targetStorage->method('getCache')->willReturn($targetCache);
		$targetStorage->expects($this->once())
			->method('copyFromStorage')
			->with($versionStorage, 'versions/1001/1699999000', 'doc.txt')
			->willReturn(true);
		$targetStorage->method('getPropagator')->willReturn($propagator);
		$this->groupMountPoint->method('getStorage')->willReturn($targetStorage);

		$version = new GroupVersion(
			timestamp: 1699999000,
			revisionId: 1699999000,
			name: 'doc.txt',
			size: 50,
			mimetype: 'text/plain',
			path: '/tf/doc.txt',
			sourceFileInfo: $sourceFile,
			backend: $this->backend,
			user: $this->user,
			metadata: [],
			versionFile: $versionFile,
			folder: $this->folderDefinition,
			currentVersion: false,
		);

		$backend = $this->getMockBuilder(VersionsBackend::class)
			->setConstructorArgs([
				$this->rootFolder,
				$this->createMock(MountProvider::class),
				$this->createMock(LoggerInterface::class),
				$this->groupVersionsMapper,
				$this->mimeTypeLoader,
				$this->userSession,
				$this->mountManager,
				$this->createMock(IStorageFactory::class),
				$this->createMock(IEventDispatcher::class),
			])
			->onlyMethods(['createVersion'])
			->getMock();
		$backend->method('createVersion');

		$backend->rollback($version);
	}

	public function testRollbackThrowsAndPropagatesNothingWhenCopyRejected(): void {
		$now = 1_700_000_000;
		$this->userSession->method('getUser')->willReturn($this->user);

		$sourceFile = $this->fileInfo($now);
		$sourceFile->method('getPermissions')->willReturn(\OCP\Constants::PERMISSION_UPDATE);
		$sourceFile->method('getInternalPath')->willReturn('doc.txt');

		$versionCacheEntry = $this->createMock(ICacheEntry::class);
		$versionCache = $this->createMock(ICache::class);
		$versionCache->method('get')->willReturn($versionCacheEntry);
		$versionStorage = $this->createMock(IStorage::class);
		$versionStorage->method('getCache')->willReturn($versionCache);

		$versionMountPoint = $this->createMock(IMountPoint::class);
		$versionMountPoint->method('getStorage')->willReturn($versionStorage);
		$versionFile = $this->createMock(File::class);
		$versionFile->method('getMountPoint')->willReturn($versionMountPoint);
		$versionFile->method('getInternalPath')->willReturn('versions/1001/1699999000');

		// quota storage rejects the overwrite
		$targetStorage = $this->createMock(IStorage::class);
		$targetStorage->method('getCache')->willReturn($this->createMock(ICache::class));
		$targetStorage->method('copyFromStorage')->willReturn(false);
		$targetStorage->expects($this->never())->method('getPropagator');
		$this->groupMountPoint->method('getStorage')->willReturn($targetStorage);

		$version = new GroupVersion(
			timestamp: 1699999000,
			revisionId: 1699999000,
			name: 'doc.txt',
			size: 50,
			mimetype: 'text/plain',
			path: '/tf/doc.txt',
			sourceFileInfo: $sourceFile,
			backend: $this->backend,
			user: $this->user,
			metadata: [],
			versionFile: $versionFile,
			folder: $this->folderDefinition,
			currentVersion: false,
		);

		$backend = $this->getMockBuilder(VersionsBackend::class)
			->setConstructorArgs([
				$this->rootFolder,
				$this->createMock(MountProvider::class),
				$this->createMock(LoggerInterface::class),
				$this->groupVersionsMapper,
				$this->mimeTypeLoader,
				$this->userSession,
				$this->mountManager,
				$this->createMock(IStorageFactory::class),
				$this->createMock(IEventDispatcher::class),
			])
			->onlyMethods(['createVersion'])
			->getMock();
		$backend->method('createVersion');

		$this->expectException(\RuntimeException::class);
		$backend->rollback($version);
	}
}
