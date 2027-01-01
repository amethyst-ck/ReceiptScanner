<?php

namespace MediaWiki\Extension\ReceiptScanner\Tests\Integration;

use FSFile;
use JobQueueGroup;
use JobSpecification;
use MediaWiki\Extension\ReceiptScanner\QueueStatus;
use MediaWiki\Extension\ReceiptScanner\ReceiptKind;
use MediaWiki\Extension\ReceiptScanner\Services\QueueStore;
use MediaWiki\Extension\ReceiptScanner\Special\SpecialUploadReceipt;
use MediaWiki\MainConfigNames;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * Covers the new-file path through processUpload(): permission check,
 * upload, and enqueue. The unit suite covers the other branches.
 *
 * @covers \MediaWiki\Extension\ReceiptScanner\Special\SpecialUploadReceipt::processUpload
 * @group Database
 */
class SpecialUploadReceiptTest extends MediaWikiIntegrationTestCase {

	private const FILE_NAME = 'ReceiptScanner-upload-test.png';

	/** A valid 1x1 PNG. */
	private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8A'
		. 'AQUBAScY42YAAAAASUVORK5CYII=';

	protected function setUp(): void {
		parent::setUp();
		// Keep uploads out of the wiki's own images directory.
		$this->overrideConfigValue(
			MainConfigNames::LocalFileRepo,
			[ 'directory' => $this->getNewTempDirectory() ]
				+ $this->getConfVar( MainConfigNames::LocalFileRepo )
		);
	}

	private function store(): QueueStore {
		return new QueueStore( $this->getServiceContainer()->getConnectionProvider() );
	}

	/**
	 * @return array{0:array, 1:string} Upload entry for processUpload() and its SHA-1.
	 */
	private function makeUpload(): array {
		$path = $this->getNewTempFile();
		file_put_contents( $path, base64_decode( self::PNG_BASE64 ) );
		return [
			[
				'name' => self::FILE_NAME,
				'tmp_name' => $path,
				'error' => UPLOAD_ERR_OK,
				'size' => filesize( $path ),
			],
			FSFile::getSha1Base36FromPath( $path ),
		];
	}

	private function processUpload( array $upload, JobQueueGroup $jobQueueGroup, User $user ): array {
		$page = new SpecialUploadReceipt(
			$this->store(),
			$jobQueueGroup,
			$this->getServiceContainer()->getRepoGroup()
		);
		$state = SpecialUploadReceipt::emptyUploadState();
		$seen = [];
		$page->processUpload( $upload, ReceiptKind::Income, $user, $seen, $state );
		return $state;
	}

	public function testNewFileIsUploadedAndEnqueued(): void {
		[ $upload, $sha1 ] = $this->makeUpload();
		$user = $this->getTestUser()->getUser();

		$pushed = [];
		$jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$jobQueueGroup->expects( $this->once() )->method( 'lazyPush' )
			->willReturnCallback( static function ( JobSpecification $job ) use ( &$pushed ): void {
				$pushed[] = $job;
			} );

		$state = $this->processUpload( $upload, $jobQueueGroup, $user );

		$this->assertSame( [], $state['errors'] );
		$this->assertSame( 1, $state['newUploads'] );

		$file = $this->getServiceContainer()->getRepoGroup()->getLocalRepo()
			->newFile( self::FILE_NAME );
		$this->assertTrue( $file->exists() );
		$this->assertSame( $sha1, $file->getSha1() );

		$row = $this->store()->findActiveBySha1( $sha1 );
		$this->assertNotNull( $row );
		$this->assertSame( self::FILE_NAME, $row['rsq_file_name'] );
		$this->assertSame( QueueStatus::Pending->value, $row['rsq_status'] );
		$this->assertSame( ReceiptKind::Income->value, $row['rsq_kind'] );
		$this->assertSame( $user->getId(), (int)$row['rsq_uploader'] );

		$this->assertSame( 'ReceiptScanJob', $pushed[0]->getType() );
		$this->assertSame( (int)$row['rsq_id'], $pushed[0]->getParams()['rsq_id'] );
	}

	public function testNewFileIsRefusedWithoutUploadPermission(): void {
		[ $upload, $sha1 ] = $this->makeUpload();
		$user = $this->getTestUser()->getUser();
		$this->overrideUserPermissions( $user, [ 'read', 'edit', 'createpage' ] );

		$jobQueueGroup = $this->createMock( JobQueueGroup::class );
		$jobQueueGroup->expects( $this->never() )->method( 'lazyPush' );

		$state = $this->processUpload( $upload, $jobQueueGroup, $user );

		$this->assertSame(
			[ wfMessage( 'receiptscanner-upload-forbidden' )
				->plaintextParams( self::FILE_NAME )->text() ],
			$state['errors']
		);
		$this->assertSame( 0, $state['newUploads'] );
		$this->assertFalse(
			$this->getServiceContainer()->getRepoGroup()->getLocalRepo()
				->newFile( self::FILE_NAME )->exists()
		);
		$this->assertNull( $this->store()->findActiveBySha1( $sha1 ) );
	}
}
