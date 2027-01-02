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

use phpbb\captcha\plugins\confirm_type;
use phpbb\captcha\plugins\plugin_interface;
use phpbb\config\config;
use phpbb\db\driver\driver_interface;
use phpbb\language\language;
use phpbb\log\log_interface;
use phpbb\request\request_interface;
use phpbb\template\template;
use phpbb\user;
use PHPUnit\Framework\Attributes\DataProvider;

class phpbb_captcha_captcha_abstract_test extends phpbb_database_test_case
{
	/** @var config */
	protected $config;

	/** @var driver_interface */
	protected $db;

	/** @var language */
	protected $language;

	/** @var log_interface */
	protected $log;

	/** @var request_interface */
	protected $request;

	/** @var template */
	protected $template;

	/** @var user */
	protected $user;

	public function getDataSet()
	{
		return $this->createXMLDataSet(__DIR__ . '/../fixtures/empty.xml');
	}

	protected function setUp(): void
	{
		parent::setUp();

		$this->db = $this->new_dbal();

		// Table is not part of the fixture, remove rows of previous tests
		$this->db->sql_query('DELETE FROM ' . CONFIRM_TABLE);

		$this->config = new config(['confirm_refresh' => 1]);
		$this->request = new phpbb_mock_request();

		$this->language = $this->createMock('\phpbb\language\language');
		$this->language->method('lang')
			->willReturnArgument(0);

		$this->log = $this->createMock('\phpbb\log\dummy');

		$this->template = $this->createMock('\phpbb\template\template');

		$this->user = $this->createMock('\phpbb\user');
		$this->user->method('is_setup')
			->willReturn(true);
		$this->user->session_id = 'session';
	}

	protected function get_captcha(confirm_type $type = confirm_type::REGISTRATION): plugin_interface
	{
		global $phpbb_root_path, $phpEx;

		$captcha = new \phpbb\captcha\plugins\turnstile($this->config, $this->db, $this->language, $this->log, $this->request, $this->template, $this->user);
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
		$captcha_reflection = new \ReflectionClass($captcha);
		$confirm_id = $captcha_reflection->getProperty('confirm_id')->getValue($captcha);
		$this->request->overwrite('confirm_id', $confirm_id);
		$this->request->overwrite('confirm_code', $captcha_reflection->getProperty('code')->getValue($captcha));

		return $confirm_id;
	}

	public function test_consume_only_once()
	{
		$confirm_id = $this->submit_solved_captcha();

		// Both requests validate the CAPTCHA before one of them consumes it
		$first = $this->get_captcha();
		$second = $this->get_captcha();
		$this->assertTrue($first->validate());
		$this->assertTrue($second->validate());

		$this->assertTrue($first->consume());
		$this->assertFalse($second->consume());

		// Both need to be solved again
		foreach ([$first, $second] as $captcha)
		{
			$captcha_reflection = new \ReflectionClass($captcha);
			$this->assertFalse($captcha->is_solved());
			$this->assertNotSame($confirm_id, $captcha_reflection->getProperty('confirm_id')->getValue($captcha));
			$this->assertempty($captcha->get_hidden_fields()['confirm_code']);
		}
	}

	public function test_consume_invalidates_solution()
	{
		$this->submit_solved_captcha();

		$captcha = $this->get_captcha();
		$this->assertTrue($captcha->validate());
		$this->assertTrue($captcha->consume());

		// Same solution is sent again by a later request
		$captcha = $this->get_captcha();
		$this->assertFalse($captcha->validate());
		$this->assertSame('CONFIRM_CODE_WRONG', $captcha->get_error());
	}

	public function test_consume_after_failed_validation()
	{
		// Plugins like Turnstile verify the response after the validation of the code failed
		$captcha = $this->get_captcha();
		$captcha_reflection = new \ReflectionClass($captcha);
		$previous_confirm_id = $captcha_reflection->getProperty('confirm_id')->getValue($captcha);
		$captcha_reflection->getProperty('confirm_id')->setValue($captcha, 'wrong');
		$this->assertFalse($captcha->validate());
		$this->assertSame('CONFIRM_CODE_WRONG', $captcha->get_error());

		$captcha_reflection->getProperty('confirm_id')->setValue($captcha, $previous_confirm_id);
		$this->assertTrue($captcha->consume());
	}

	public function test_consume_other_session()
	{
		$this->submit_solved_captcha();

		$captcha = $this->get_captcha();
		$this->assertTrue($captcha->validate());

		$this->user->session_id = 'other_session';
		$this->assertFalse($captcha->consume());

		$this->user->session_id = 'session';
		$this->assertTrue($this->get_captcha()->validate());
	}

	public static function data_consume_types(): array
	{
		return [
			'registration'	=> [confirm_type::REGISTRATION],
			'login'			=> [confirm_type::LOGIN],
			'post'			=> [confirm_type::POST],
			'report'		=> [confirm_type::REPORT],
		];
	}

	#[DataProvider('data_consume_types')]
	public function test_consume_types(confirm_type $type)
	{
		// CAPTCHA of another type must not be consumed
		$other_type = $type === confirm_type::REGISTRATION ? confirm_type::LOGIN : confirm_type::REGISTRATION;
		$other_captcha = $this->get_captcha($other_type);

		$captcha = $this->get_captcha($type);
		$this->assertTrue($captcha->consume());
		$this->assertTrue($other_captcha->consume());
	}
}
