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

use PHPUnit\Framework\Attributes\DataProvider;

class phpbb_captcha_qa_test extends \phpbb_database_test_case
{
	protected $request;

	/** @var \phpbb\captcha\plugins\qa */
	protected $qa;

	public function getDataSet()
	{
		return $this->createXMLDataSet(__DIR__ . '/../fixtures/empty.xml');
	}

	protected function setUp(): void
	{
		global $db, $request, $phpbb_container;

		$db = $this->new_dbal();
		$db_doctrine = $this->new_doctrine_dbal();

		parent::setUp();

		$request = new \phpbb_mock_request();
		$phpbb_container = new \phpbb_mock_container_builder();
		$factory = new \phpbb\db\tools\factory();
		$phpbb_container->set('dbal.tools', $factory->get($db_doctrine));
		$this->qa = new \phpbb\captcha\plugins\qa('phpbb_captcha_questions', 'phpbb_captcha_answers', 'phpbb_qa_confirm');
	}

	public function test_is_installed()
	{
		$this->assertTrue($this->qa->is_installed());
	}

	public function test_set_get_name()
	{
		$this->assertNull($this->qa->get_service_name());
		$this->qa->set_name('foobar');
		$this->assertSame('foobar', $this->qa->get_service_name());
	}

	public static function data_acp_get_question_input()
	{
		return array(
			array("foobar\ntest\nyes", array(
				'question_text'	=> '',
				'strict'	=> false,
				'lang_iso'	=> '',
				'answers'	=> array('foobar', 'test', 'yes')
			)),
			array("foobar\ntest\n \nyes", array(
				'question_text'	=> '',
				'strict'	=> false,
				'lang_iso'	=> '',
				'answers'	=> array(
					0 => 'foobar',
					1 => 'test',
					3 => 'yes',
				)
			)),
			array('', array(
				'question_text'	=> '',
				'strict'	=> false,
				'lang_iso'	=> '',
				'answers'	=> '',
			)),
		);
	}

	#[DataProvider('data_acp_get_question_input')]
	public function test_acp_get_question_input($value, $expected)
	{
		global $request;
		$request->overwrite('answers', $value);

		$this->assertEquals($expected, $this->qa->acp_get_question_input());
	}

	protected function get_initialised_qa(): \phpbb\captcha\plugins\qa
	{
		$qa = new \phpbb\captcha\plugins\qa('phpbb_captcha_questions', 'phpbb_captcha_answers', 'phpbb_qa_confirm');
		$qa->init(CONFIRM_REG);

		return $qa;
	}

	public function test_consume_only_once()
	{
		global $cache, $config, $db, $request, $user;

		$cache = new \phpbb\cache\driver\dummy();
		$config = new \phpbb\config\config(['default_lang' => 'en']);
		$user = $this->createMock('\phpbb\user');
		$user->session_id = 'session';
		$user->lang_name = 'en';

		if (!$this->qa->is_installed())
		{
			$this->qa->install();
		}

		// Tables are not part of the fixture, remove rows of previous tests
		foreach (['phpbb_captcha_questions', 'phpbb_captcha_answers', 'phpbb_qa_confirm'] as $table)
		{
			$db->sql_query('DELETE FROM ' . $table);
		}

		$db->sql_query('INSERT INTO phpbb_captcha_questions ' . $db->sql_build_array('INSERT', [
			'strict'		=> 0,
			'lang_id'		=> 1,
			'lang_iso'		=> 'en',
			'question_text'	=> 'question',
		]));
		$db->sql_query('INSERT INTO phpbb_captcha_answers ' . $db->sql_build_array('INSERT', [
			'question_id'	=> (int) $db->sql_nextid(),
			'answer_text'	=> 'answer',
		]));

		$confirm_id = $this->get_initialised_qa()->get_hidden_fields()['qa_confirm_id'];
		$request = new \phpbb_mock_request([], [
			'qa_confirm_id'	=> $confirm_id,
			'qa_answer'		=> 'answer',
		]);

		// Both requests validate the CAPTCHA before one of them consumes it
		$first = $this->get_initialised_qa();
		$second = $this->get_initialised_qa();
		$this->assertFalse($first->validate());
		$this->assertFalse($second->validate());

		$this->assertTrue($first->consume());
		$this->assertFalse($second->consume());

		// Both need to be solved again
		foreach ([$first, $second] as $qa)
		{
			$hidden_fields = $qa->get_hidden_fields();

			$this->assertFalse($qa->is_solved());
			$this->assertNotSame($confirm_id, $hidden_fields['qa_confirm_id']);
			$this->assertArrayNotHasKey('qa_answer', $hidden_fields);
		}
	}
}
