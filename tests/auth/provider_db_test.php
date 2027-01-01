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

class phpbb_auth_provider_db_test extends phpbb_database_test_case
{
	/** @var \phpbb\db\driver\driver_interface */
	protected $db;

	/** @var \phpbb\auth\provider\db */
	protected $provider;

	/** @var int Number of passwords that were checked */
	protected $password_checks = 0;

	/** @var int Number of logins to start while a password is being checked */
	protected $overlapping_logins = 0;

	public function getDataSet()
	{
		return $this->createXMLDataSet(__DIR__ . '/fixtures/user.xml');
	}

	public function test_login()
	{
		global $phpbb_root_path, $phpEx;

		$db = $this->new_dbal();
		$config = new \phpbb\config\config(array(
			'ip_login_limit_max'			=> 0,
			'ip_login_limit_use_forwarded' 	=> 0,
			'max_login_attempts' 			=> 0,
			));
		$lang_loader = new \phpbb\language\language_file_loader($phpbb_root_path, $phpEx);
		$lang = new \phpbb\language\language($lang_loader);
		$request = $this->createMock('\phpbb\request\request');
		$user = new \phpbb\user($lang, '\phpbb\datetime');
		$driver_helper = new \phpbb\passwords\driver\helper($config);
		$passwords_drivers = array(
			'passwords.driver.bcrypt_2y'	=> new \phpbb\passwords\driver\bcrypt_2y($config, $driver_helper),
			'passwords.driver.bcrypt'		=> new \phpbb\passwords\driver\bcrypt($config, $driver_helper),
			'passwords.driver.salted_md5'	=> new \phpbb\passwords\driver\salted_md5($config, $driver_helper),
			'passwords.driver.phpass'		=> new \phpbb\passwords\driver\phpass($config, $driver_helper),
		);

		$passwords_helper = new \phpbb\passwords\helper;
		// Set up passwords manager
		$passwords_manager = new \phpbb\passwords\manager($config, $passwords_drivers, $passwords_helper, array_keys($passwords_drivers));

		$phpbb_container = new phpbb_mock_container_builder();
		$plugins = new \phpbb\di\service_collection($phpbb_container);
		$plugins->add('core.captcha.plugins.nogd');
		$phpbb_container->set(
			'captcha.factory',
			new \phpbb\captcha\factory($phpbb_container, $plugins)
		);
		$phpbb_container->set(
			'core.captcha.plugins.nogd',
			new \phpbb\captcha\plugins\nogd()
		);
		/** @var \phpbb\captcha\factory $captcha_factory */
		$captcha_factory = $phpbb_container->get('captcha.factory');

		$provider = new \phpbb\auth\provider\db($captcha_factory, $config, $db, $passwords_manager, $request, $user, $phpbb_root_path, $phpEx);
		$password_hash = '$2y$10$4RmpyVu2y8Yf/lP3.yQBquKvE54TCUuEDEBJYY6FDDFN3LcbCGz9i';

		$expected = array(
			'status'		=> LOGIN_SUCCESS,
			'error_msg'		=> false,
			'user_row'		=> array(
				'user_id' 				=> '1',
				'username' 				=> 'foobar',
				'user_password'			=> $password_hash,
				'user_passchg' 			=> '0',
				'user_email' 			=> 'example@example.com',
				'user_type' 			=> '0',
				'user_login_attempts' 	=> '0',
				),
		);

		$login_return = $provider->login('foobar', 'example');
		$this->assertEquals($expected['status'], $login_return['status']);
		$this->assertEquals($expected['error_msg'], $login_return['error_msg']);

		foreach ($expected['user_row'] as $key => $value)
		{
			$this->assertEquals($value, $login_return['user_row'][$key]);
		}

		// Check if convert works
		$login_return = $provider->login('foobar2', 'example');
		$this->assertStringStartsWith('$2y$10$', $login_return['user_row']['user_password']);
	}

	/**
	 * Set up provider for testing login limits, only "correct" is accepted as password
	 *
	 * @param array $config_data Config values to override, limits are disabled by default
	 * @param bool $captcha_solved Whether the CAPTCHA should be treated as solved
	 */
	protected function setup_limit_provider(array $config_data, bool $captcha_solved = false): void
	{
		global $phpbb_root_path, $phpEx;

		$this->db = $this->new_dbal();

		// Table is not part of the fixture, remove attempts of previous tests
		$this->db->sql_query('DELETE FROM ' . LOGIN_ATTEMPT_TABLE);

		$config = new \phpbb\config\config(array_merge([
			'captcha_plugin'				=> 'core.captcha.plugins.nogd',
			'ip_login_limit_max'			=> 0,
			'ip_login_limit_time'			=> 21600,
			'ip_login_limit_use_forwarded'	=> 0,
			'max_login_attempts'			=> 0,
		], $config_data));

		$lang_loader = new \phpbb\language\language_file_loader($phpbb_root_path, $phpEx);
		$user = new \phpbb\user(new \phpbb\language\language($lang_loader), '\phpbb\datetime');
		$user->ip = '127.0.0.1';
		$user->browser = 'phpBB tests';
		$user->forwarded_for = '';

		$captcha = $this->createMock('\phpbb\captcha\plugins\nogd');
		$captcha->method('validate')
			->willReturn($captcha_solved ? false : 'CONFIRM_CODE_WRONG');
		$captcha->method('get_login_error_attempts')
			->willReturn('LOGIN_ERROR_ATTEMPTS');

		$captcha_factory = $this->createMock('\phpbb\captcha\factory');
		$captcha_factory->method('get_instance')
			->willReturn($captcha);
		$captcha_factory->method('consume')
			->willReturn(true);

		// Logins started during the password check simulate requests processed in parallel
		$passwords_manager = $this->createMock('\phpbb\passwords\manager');
		$passwords_manager->method('check')
			->willReturnCallback(function ($password) {
				$this->password_checks++;

				if ($this->overlapping_logins > 0)
				{
					$this->overlapping_logins--;
					$this->provider->login('foobar', 'wrong');
				}

				return $password === 'correct';
			});

		$request = $this->createMock('\phpbb\request\request');

		$this->provider = new \phpbb\auth\provider\db($captcha_factory, $config, $this->db, $passwords_manager, $request, $user, $phpbb_root_path, $phpEx);
	}

	/**
	 * Login multiple times with wrong password
	 *
	 * @param string $username Username
	 * @param int $count Number of logins
	 *
	 * @return array Login status of each login
	 */
	protected function login_wrong_password(string $username, int $count): array
	{
		$status = [];
		for ($i = 0; $i < $count; $i++)
		{
			$status[] = $this->provider->login($username, 'wrong')['status'];
		}

		return $status;
	}

	protected function assert_user_login_attempts(int $expected): void
	{
		$sql = 'SELECT user_login_attempts
			FROM ' . USERS_TABLE . '
			WHERE user_id = 1';
		$result = $this->db->sql_query($sql);
		$user_login_attempts = (int) $this->db->sql_fetchfield('user_login_attempts');
		$this->db->sql_freeresult($result);

		$this->assertSame($expected, $user_login_attempts);
	}

	public function data_login_limit(): array
	{
		return [
			'user limit' => [
				['max_login_attempts' => 3],
				'foobar',
				[LOGIN_ERROR_PASSWORD, LOGIN_ERROR_PASSWORD, LOGIN_ERROR_PASSWORD, LOGIN_ERROR_ATTEMPTS, LOGIN_ERROR_ATTEMPTS],
				3,
				3,
			],
			'user limit with unknown user' => [
				['max_login_attempts' => 1],
				'unknown',
				[LOGIN_ERROR_USERNAME, LOGIN_ERROR_USERNAME, LOGIN_ERROR_USERNAME],
				0,
				0,
			],
			'ip limit' => [
				['ip_login_limit_max' => 3],
				'foobar',
				[LOGIN_ERROR_PASSWORD, LOGIN_ERROR_PASSWORD, LOGIN_ERROR_PASSWORD, LOGIN_ERROR_ATTEMPTS, LOGIN_ERROR_ATTEMPTS],
				3,
				3,
			],
			'ip limit with unknown user' => [
				['ip_login_limit_max' => 3],
				'unknown',
				[LOGIN_ERROR_USERNAME, LOGIN_ERROR_USERNAME, LOGIN_ERROR_USERNAME, LOGIN_ERROR_ATTEMPTS, LOGIN_ERROR_ATTEMPTS],
				0,
				0,
			],
			'ip limit reached before user limit' => [
				['ip_login_limit_max' => 1, 'max_login_attempts' => 3],
				'foobar',
				[LOGIN_ERROR_PASSWORD, LOGIN_ERROR_ATTEMPTS, LOGIN_ERROR_ATTEMPTS],
				1,
				1,
			],
			'limits disabled' => [
				[],
				'foobar',
				[LOGIN_ERROR_PASSWORD, LOGIN_ERROR_PASSWORD, LOGIN_ERROR_PASSWORD, LOGIN_ERROR_PASSWORD, LOGIN_ERROR_PASSWORD],
				5,
				5,
			],
		];
	}

	/**
	 * @dataProvider data_login_limit
	 */
	public function test_login_limit(array $config_data, string $username, array $expected_status, int $expected_checks, int $expected_attempts)
	{
		$this->setup_limit_provider($config_data);

		$this->assertSame($expected_status, $this->login_wrong_password($username, count($expected_status)));
		$this->assertSame($expected_checks, $this->password_checks);
		$this->assert_user_login_attempts($expected_attempts);
	}

	public function data_login_limit_overlapping(): array
	{
		return [
			'user limit'	=> [['max_login_attempts' => 3]],
			'ip limit'		=> [['ip_login_limit_max' => 3]],
		];
	}

	/**
	 * @dataProvider data_login_limit_overlapping
	 */
	public function test_login_limit_overlapping(array $config_data)
	{
		$this->setup_limit_provider($config_data);
		$this->overlapping_logins = 10;

		$this->provider->login('foobar', 'wrong');

		$this->assertSame(3, $this->password_checks);
		$this->assert_user_login_attempts(3);
	}

	public function test_login_limit_above_maximum()
	{
		$this->setup_limit_provider(['max_login_attempts' => LOGIN_ATTEMPTS_MAX + 1]);

		$status = $this->login_wrong_password('foobar', LOGIN_ATTEMPTS_MAX + 1);

		$this->assertSame(LOGIN_ERROR_PASSWORD, $status[LOGIN_ATTEMPTS_MAX - 1]);
		$this->assertSame(LOGIN_ERROR_ATTEMPTS, $status[LOGIN_ATTEMPTS_MAX]);
		$this->assertSame(LOGIN_ATTEMPTS_MAX, $this->password_checks);
		$this->assert_user_login_attempts(LOGIN_ATTEMPTS_MAX);
	}

	public function test_login_limit_captcha_solved()
	{
		$this->setup_limit_provider(['max_login_attempts' => 3], true);

		// Every attempt is counted exactly once, also when the limit was reached
		$this->login_wrong_password('foobar', 5);
		$this->assertSame(5, $this->password_checks);
		$this->assert_user_login_attempts(5);

		$this->assertSame(LOGIN_SUCCESS, $this->provider->login('foobar', 'correct')['status']);
		$this->assert_user_login_attempts(0);
	}

	public function test_login_success_resets_attempts()
	{
		$this->setup_limit_provider(['max_login_attempts' => 3]);

		$this->assertSame(LOGIN_SUCCESS, $this->provider->login('foobar', 'correct')['status']);
		$this->assert_user_login_attempts(0);

		$this->login_wrong_password('foobar', 2);
		$this->assert_user_login_attempts(2);

		$this->assertSame(LOGIN_SUCCESS, $this->provider->login('foobar', 'correct')['status']);
		$this->assert_user_login_attempts(0);
	}
}
