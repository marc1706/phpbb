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

class phpbb_captcha_captcha_abstract_test extends phpbb_database_test_case
{
	public function getDataSet()
	{
		return $this->createXMLDataSet(__DIR__ . '/../fixtures/empty.xml');
	}

	protected function setUp(): void
	{
		global $config, $db, $request, $user;

		parent::setUp();

		$db = $this->new_dbal();

		// Table is not part of the fixture, remove rows of previous tests
		$db->sql_query('DELETE FROM ' . CONFIRM_TABLE);

		$config = new \phpbb\config\config(['confirm_refresh' => 1]);
		$request = new phpbb_mock_request();

		$user = $this->createMock('\phpbb\user');
		$user->method('is_setup')
			->willReturn(true);
		$user->session_id = 'session';
		$user->lang = ['CONFIRM_CODE_WRONG' => 'CONFIRM_CODE_WRONG'];
	}

	protected function get_captcha(int $type = CONFIRM_REG): \phpbb\captcha\plugins\nogd
	{
		$captcha = new \phpbb\captcha\plugins\nogd();
		$captcha->init($type);

		return $captcha;
	}

	/**
	 * Create CAPTCHA and set up request with its solution
	 *
	 * @return string Confirm ID
	 */
	protected function submit_solved_captcha(): string
	{
		global $request;

		$captcha = $this->get_captcha();
		$request = new phpbb_mock_request([], [
			'confirm_id'	=> $captcha->confirm_id,
			'confirm_code'	=> $captcha->code,
		]);

		return $captcha->confirm_id;
	}

	public function test_consume_only_once()
	{
		$confirm_id = $this->submit_solved_captcha();

		// Both requests validate the CAPTCHA before one of them consumes it
		$first = $this->get_captcha();
		$second = $this->get_captcha();
		$this->assertFalse($first->validate());
		$this->assertFalse($second->validate());

		$this->assertTrue($first->consume());
		$this->assertFalse($second->consume());

		// Both need to be solved again
		foreach ([$first, $second] as $captcha)
		{
			$this->assertFalse($captcha->is_solved());
			$this->assertNotSame($confirm_id, $captcha->confirm_id);
			$this->assertArrayNotHasKey('confirm_code', $captcha->get_hidden_fields());
		}
	}

	public function test_consume_invalidates_solution()
	{
		$this->submit_solved_captcha();

		$captcha = $this->get_captcha();
		$this->assertFalse($captcha->validate());
		$this->assertTrue($captcha->consume());

		// Same solution is sent again by a later request
		$this->assertSame('CONFIRM_CODE_WRONG', $this->get_captcha()->validate());
	}

	public function test_consume_after_failed_validation()
	{
		// Plugins like reCAPTCHA verify the response after the validation of the code failed
		$captcha = $this->get_captcha();
		$captcha->confirm_code = 'wrong';
		$this->assertSame('CONFIRM_CODE_WRONG', $captcha->validate());

		$this->assertTrue($captcha->consume());
	}

	public function test_consume_other_session()
	{
		global $user;

		$this->submit_solved_captcha();

		$captcha = $this->get_captcha();
		$this->assertFalse($captcha->validate());

		$user->session_id = 'other_session';
		$this->assertFalse($captcha->consume());

		$user->session_id = 'session';
		$this->assertFalse($this->get_captcha()->validate());
	}
}
