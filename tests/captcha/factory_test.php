<?php
/**
 *
 * This file is part of the phpBB Forum Software package.
 *
 * @copyright (c) phpBB Limited <https://www.phpbb.com>
 * @license GNU General Public License, version 2 (GPL-2.0)
 *
 * For full copyright and license information, please see
 * the docs/CREDITS.txt file.
 *
 */

class phpbb_captcha_factory_test extends phpbb_test_case
{
	/** @var \phpbb\captcha\factory */
	protected $factory;

	protected function setUp(): void
	{
		parent::setUp();

		$container = new phpbb_mock_container_builder();
		$this->factory = new \phpbb\captcha\factory($container, new \phpbb\di\service_collection($container));
	}

	public function data_consume(): array
	{
		return [
			[true],
			[false],
		];
	}

	/**
	 * @dataProvider data_consume
	 */
	public function test_consume(bool $consumed)
	{
		$captcha = $this->createMock('\phpbb\captcha\plugins\nogd');
		$captcha->expects($this->once())
			->method('consume')
			->willReturn($consumed);
		$captcha->expects($this->never())
			->method('reset');

		$this->assertSame($consumed, $this->factory->consume($captcha));
	}

	public function test_consume_not_supported()
	{
		$captcha = $this->getMockBuilder(\stdClass::class)
			->setMethods(['reset'])
			->getMock();
		$captcha->expects($this->once())
			->method('reset');

		$this->assertTrue($this->factory->consume($captcha));
	}
}
