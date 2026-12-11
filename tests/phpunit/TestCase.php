<?php

namespace HM\MediaPiiCleaner\Tests;

use Brain\Monkey;
use Brain\Monkey\Filters;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Base test case: wires Brain\Monkey and Mockery lifecycle into PHPUnit.
 */
abstract class TestCase extends PHPUnitTestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp() : void {
		parent::setUp();
		Monkey\setUp();
	}

	protected function tearDown() : void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Opt in to quarantine for the rest of the test, as a site does with the filter.
	 */
	protected function enable_quarantine() : void {
		Filters\expectApplied( 'hm_media_pii_cleaner_quarantine' )->zeroOrMoreTimes()->andReturn( true );
	}
}
