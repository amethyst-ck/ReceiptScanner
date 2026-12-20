<?php

namespace MediaWiki\Extension\ReceiptScanner\Tests\Unit;

use MediaWiki\Extension\ReceiptScanner\LedgerKindFilter;
use MediaWiki\Extension\ReceiptScanner\Services\LedgerStore;
use MediaWiki\Extension\ReceiptScanner\Special\SpecialLedger;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Request\WebRequest;
use MediaWikiUnitTestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Special:Ledger's filter defaults when the request leaves them out.
 *
 * @covers \MediaWiki\Extension\ReceiptScanner\Special\SpecialLedger
 */
class SpecialLedgerFiltersTest extends MediaWikiUnitTestCase {

	/**
	 * A request that ignores getRawVal()'s second argument, as MediaWiki
	 * 1.47 does, so these tests catch a call relying on it on 1.43 too.
	 */
	private function request( array $params ): WebRequest {
		return new class( $params ) extends FauxRequest {
			public function getRawVal( $name, $default = null ): ?string {
				return parent::getRawVal( $name );
			}
		};
	}

	private function parseFilters( array $params ): array {
		$page = ( new ReflectionClass( SpecialLedger::class ) )->newInstanceWithoutConstructor();
		$m = new ReflectionMethod( $page, 'parseFilters' );
		$m->setAccessible( true );
		return $m->invoke( $page, $this->request( $params ) );
	}

	public function testMissingRangeDefaultsToThisYear(): void {
		$filters = $this->parseFilters( [] );
		$this->assertSame( 'this_year', $filters['preset'] );
		[ $from, $to ] = LedgerStore::presetRange( 'this_year' );
		$this->assertSame( $from, $filters['from'] );
		$this->assertSame( $to, $filters['to'] );
	}

	public function testMissingKindDefaultsToBoth(): void {
		$this->assertSame( LedgerKindFilter::Both->value, $this->parseFilters( [] )['kind'] );
	}

	public function testGivenRangeAndKindAreKept(): void {
		$filters = $this->parseFilters( [ 'range' => 'last_year', 'kind' => 'income' ] );
		$this->assertSame( 'last_year', $filters['preset'] );
		$this->assertSame( LedgerStore::presetRange( 'last_year' ), [ $filters['from'], $filters['to'] ] );
		$this->assertSame( 'income', $filters['kind'] );
	}

	public function testCustomRangeKeepsTheGivenDates(): void {
		$filters = $this->parseFilters(
			[ 'range' => 'custom', 'from' => '2026-03-01', 'to' => '2026-03-31' ]
		);
		$this->assertSame( 'custom', $filters['preset'] );
		$this->assertSame( '2026-03-01', $filters['from'] );
		$this->assertSame( '2026-03-31', $filters['to'] );
	}
}
