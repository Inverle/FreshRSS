<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AuthTest extends \PHPUnit\Framework\TestCase {
	private const USERS = ['phpunit-alice', 'phpunit-mallory'];

	#[\Override]
	protected function setUp(): void {
		foreach (self::USERS as $user) {
			mkdir(USERS_PATH . '/' . $user);
			file_put_contents(USERS_PATH . '/' . $user . '/config.php',
				'<?php return ' . var_export(['passwordHash' => "hash-$user", 'token' => "token-$user",
					'is_admin' => $user === 'phpunit-alice'], true) . ';');
		}
	}

	#[\Override]
	protected function tearDown(): void {
		foreach (self::USERS as $user) {
			recursive_unlink(USERS_PATH . '/' . $user);
		}
	}

	public function testRefusedSessionWithTokenLoadsConfigurationOfTokenUser(): void {
		FreshRSS_Context::initSystem();
		FreshRSS_Context::systemConf()->auth_type = 'form';
		Minz_Session::init('FreshRSS', volatile: true);
		Minz_Session::_params([
			Minz_User::CURRENT_USER => 'phpunit-mallory',
			'loginOk' => true,
			'passwordHash' => 'outdated',
		]);
		Minz_Request::_params(['user' => 'phpunit-alice', 'token' => 'token-phpunit-alice']);

		self::assertFalse(FreshRSS_Auth::init());
		self::assertSame('phpunit-alice', Minz_User::name());
		self::assertSame('hash-phpunit-alice', FreshRSS_Context::userConf()->passwordHash);
	}

	public function testFormAuthRefusesSessionWhenPasswordHashIsEmpty(): void {
		file_put_contents(USERS_PATH . '/phpunit-alice/config.php',
			'<?php return ' . var_export(['passwordHash' => ''], true) . ';');
		FreshRSS_Context::initSystem();
		FreshRSS_Context::systemConf()->auth_type = 'form';
		Minz_Session::init('FreshRSS', volatile: true);
		Minz_Session::_params([
			Minz_User::CURRENT_USER => 'phpunit-alice',
			'loginOk' => true,
			'passwordHash' => '',
		]);

		self::assertFalse(FreshRSS_Auth::init());
	}

	/** @return array<string,array{string,bool}> */
	public static function provideSessionsFromBeforeNoAuthentication(): array {
		return [
			'previous default user' => ['phpunit-mallory', true],
			'login page' => [Minz_User::INTERNAL_USER, false],
			'internal user' => [Minz_User::INTERNAL_USER, true],
		];
	}

	#[DataProvider('provideSessionsFromBeforeNoAuthentication')]
	public function testNoAuthenticationAlwaysUsesTheDefaultUser(string $sessionUser, bool $loginOk): void {
		FreshRSS_Context::initSystem();
		FreshRSS_Context::systemConf()->auth_type = 'none';
		FreshRSS_Context::systemConf()->default_user = 'phpunit-alice';
		Minz_Session::init('FreshRSS', volatile: true);
		Minz_Session::_params([
			Minz_User::CURRENT_USER => $sessionUser,
			'loginOk' => $loginOk,
			'csrf' => 'previous',
			'lastReauth' => time(),
		]);

		self::assertTrue(FreshRSS_Auth::init());
		self::assertSame('phpunit-alice', Minz_User::name());
		self::assertSame('hash-phpunit-alice', FreshRSS_Context::userConf()->passwordHash);
		self::assertFalse(FreshRSS_Auth::isCsrfOk('previous'));
		self::assertSame(0, Minz_Session::paramInt('lastReauth'));
	}

	public function testNoAuthenticationKeepsTheUserWhoWasAlreadyGivenAccess(): void {
		FreshRSS_Context::initSystem();
		FreshRSS_Context::systemConf()->auth_type = 'none';
		FreshRSS_Context::systemConf()->default_user = 'phpunit-alice';
		Minz_Session::init('FreshRSS', volatile: true);

		// Like `actualize_script.php`
		foreach (self::USERS as $user) {
			FreshRSS_Context::initUser($user);
			FreshRSS_Auth::giveAccess();
			self::assertTrue(FreshRSS_Auth::init());
			self::assertSame($user, Minz_User::name());
			self::assertSame("hash-$user", FreshRSS_Context::userConf()->passwordHash);
		}
	}

	public function testReauthenticationIsBoundToTheUserWhoPerformedIt(): void {
		FreshRSS_Context::initSystem();
		FreshRSS_Context::systemConf()->auth_type = 'form';
		Minz_Session::init('FreshRSS', volatile: true);
		Minz_Session::_params([
			Minz_User::CURRENT_USER => 'phpunit-alice',
			'lastReauth' => time(),
			'lastReauthUser' => 'phpunit-mallory',
		]);

		// A reauthentication previously performed by another user of the same session does not count
		self::assertTrue(FreshRSS_Auth::needsReauth());

		Minz_Session::_param('lastReauthUser', 'phpunit-alice');
		self::assertFalse(FreshRSS_Auth::needsReauth());
	}

	private static function setSalt(string $salt): void {
		FreshRSS_Context::systemConf()->__set('salt', $salt);	// Read-only property
	}

	public function testCookieNamesAreSpecificToTheSalt(): void {
		FreshRSS_Context::initSystem();
		self::setSalt('');
		self::assertSame('FreshRSS', FreshRSS_Auth::sessionName());
		self::assertSame('FreshRSS_login', FreshRSS_FormAuth::cookieName());

		self::setSalt('phpunit-salt-1');
		$id = substr(hash_hmac('sha256', 'cookie', 'phpunit-salt-1'), 0, 8);
		self::assertSame('FreshRSS_' . $id, FreshRSS_Auth::sessionName());
		self::assertSame('FreshRSS_login_' . $id, FreshRSS_FormAuth::cookieName());
		self::assertMatchesRegularExpression('/^FreshRSS_[0-9a-f]{8}$/', FreshRSS_Auth::sessionName());

		self::setSalt('phpunit-salt-2');
		self::assertNotSame('FreshRSS_' . $id, FreshRSS_Auth::sessionName());
	}

	/** @param array<string,mixed> $data */
	private static function createLegacySession(array $data): string {
		session_name(FreshRSS_Auth::LEGACY_SESSION_NAME);
		session_start();
		$_SESSION = $data;
		$id = session_id() ?: '';
		session_write_close();
		session_id('');
		$_SESSION = [];
		return $id;
	}

	/** @return array<string,array{array<string,mixed>,bool}> */
	public static function provideLegacySessions(): array {
		$login = [Minz_User::CURRENT_USER => 'phpunit-alice', 'loginOk' => true, 'passwordHash' => 'hash-phpunit-alice', 'language' => 'pl'];
		return [
			'login on this instance' => [$login, true],
			'other password hash (e.g. another instance)' => [['passwordHash' => 'hash-of-another-instance'] + $login, false],
			'unknown user' => [[Minz_User::CURRENT_USER => 'phpunit-unknown'] + $login, false],
			'not logged in' => [['loginOk' => false] + $login, false],
			'without password hash' => [['passwordHash' => ''] + $login, false],
		];
	}

	/** @param array<string,mixed> $data */
	#[\PHPUnit\Framework\Attributes\DataProvider('provideLegacySessions')]
	public function testLegacySessionIsContinuedOnlyIfLoginOnThisInstance(array $data, bool $continued): void {
		$savePath = sys_get_temp_dir() . '/frss_test_sessions_' . bin2hex(random_bytes(4));
		mkdir($savePath, 0700);
		ini_set('session.save_path', $savePath);
		ini_set('session.use_strict_mode', '1');
		FreshRSS_Context::initSystem();
		FreshRSS_Context::systemConf()->auth_type = 'form';
		self::setSalt('phpunit-salt');

		$legacyId = self::createLegacySession($data);
		$legacyFile = $savePath . '/sess_' . $legacyId;
		$legacyContent = file_get_contents($legacyFile);
		$_COOKIE = [FreshRSS_Auth::LEGACY_SESSION_NAME => $legacyId];

		FreshRSS_Auth::initSession();

		self::assertSame(FreshRSS_Auth::sessionName(), session_name());
		self::assertNotSame($legacyId, session_id(), 'The session must get a new ID');
		self::assertSame($continued ? 'hash-phpunit-alice' : '', Minz_Session::paramString('passwordHash'));
		self::assertSame($continued ? 'pl' : '', Minz_Session::paramString('language'));
		self::assertSame($legacyContent, file_get_contents($legacyFile), 'The legacy session must not be changed');

		recursive_unlink($savePath);
	}

	public function testUnknownLegacySessionIDIsNotAccepted(): void {
		$savePath = sys_get_temp_dir() . '/frss_test_sessions_' . bin2hex(random_bytes(4));
		mkdir($savePath, 0700);
		ini_set('session.save_path', $savePath);
		FreshRSS_Context::initSystem();
		FreshRSS_Context::systemConf()->auth_type = 'form';
		self::setSalt('phpunit-salt');
		$attackerId = str_repeat('a1', 16);
		$_COOKIE = [FreshRSS_Auth::LEGACY_SESSION_NAME => $attackerId];

		FreshRSS_Auth::initSession();

		self::assertNotSame($attackerId, session_id());
		self::assertFileDoesNotExist($savePath . '/sess_' . $attackerId);
		self::assertSame([], $_SESSION);

		recursive_unlink($savePath);
	}

	public function testLegacyLoginCookieIsAcceptedOnlyWithATokenOfThisInstance(): void {
		FreshRSS_Context::initSystem();
		self::setSalt('phpunit-salt');
		Minz_Session::init('FreshRSS', volatile: true);
		$token = bin2hex(random_bytes(32));
		$tokenFile = DATA_PATH . '/tokens/' . $token . '.txt';

		$_COOKIE = ['FreshRSS_login' => $token];
		self::assertSame([], FreshRSS_FormAuth::getCredentialsFromCookie(), 'Token of another instance');

		file_put_contents($tokenFile, "phpunit-alice\thash-phpunit-alice");
		self::assertSame(['phpunit-alice', 'hash-phpunit-alice'], FreshRSS_FormAuth::getCredentialsFromCookie());

		FreshRSS_FormAuth::deleteCookie();
		self::assertFileDoesNotExist($tokenFile, 'Logging out must revoke the legacy token too');
	}

	public function testReauthSecondsLeft(): void {
		FreshRSS_Context::initSystem();
		FreshRSS_Context::systemConf()->auth_type = 'form';
		FreshRSS_Context::systemConf()->_attribute('reauth_required', true);
		FreshRSS_Context::systemConf()->_attribute('reauth_time', 600);
		Minz_Session::init('FreshRSS', volatile: true);
		Minz_Session::_params([
			Minz_User::CURRENT_USER => 'phpunit-alice',
			'lastReauth' => time() - 100,
			'lastReauthUser' => 'phpunit-alice',
		]);

		$secondsLeft = FreshRSS_Auth::reauthSecondsLeft();
		self::assertNotNull($secondsLeft);
		self::assertEqualsWithDelta(500, $secondsLeft, 2);
		self::assertFalse(FreshRSS_Auth::needsReauth());

		Minz_Session::_param('lastReauth', time() - 700);
		self::assertLessThan(0, FreshRSS_Auth::reauthSecondsLeft());
		self::assertTrue(FreshRSS_Auth::needsReauth());

		// Never needed: no countdown for the reauthentication dialog
		FreshRSS_Context::systemConf()->_attribute('reauth_required', false);
		self::assertNull(FreshRSS_Auth::reauthSecondsLeft());
		self::assertFalse(FreshRSS_Auth::needsReauth());
		FreshRSS_Context::systemConf()->_attribute('reauth_required', true);
		FreshRSS_Context::systemConf()->auth_type = 'none';
		self::assertNull(FreshRSS_Auth::reauthSecondsLeft());
	}

	/** @return \Generator<int, array{array{c?:mixed,a?:mixed,params?:mixed},string}> */
	public static function provideReauthReason(): \Generator {
		yield [['c' => 'configure', 'a' => 'system'], 'Required for: System configuration'];
		yield [['c' => 'auth', 'a' => 'index'], 'Required for: Authentication'];
		yield [['c' => 'auth'], 'Required for: Authentication'];	// Default action
		yield [['c' => 'user', 'a' => 'profile'], 'Required for: Profile'];
		yield [['c' => 'api', 'a' => 'updatePassword'], 'Required for: Profile'];
		yield [['c' => 'update', 'a' => 'apply'], 'Required for: Update'];
		yield [['c' => 'user', 'a' => 'manage'], 'Required for: Manage users'];
		yield [['c' => 'user', 'a' => 'details', 'params' => ['username' => 'phpunit-alice']], 'Required for: Manage users (“phpunit-alice”)'];
		yield [['c' => 'user', 'a' => 'delete', 'params' => ['username' => 'phpunit-alice']], 'Required for: Manage users (“phpunit-alice”)'];
		// Only the name of an existing user or extension, never text from the request
		yield [['c' => 'user', 'a' => 'details', 'params' => ['username' => 'phpunit-nobody']], 'Required for: Manage users'];
		yield [['c' => 'user', 'a' => 'details', 'params' => ['username' => '<b>Bob</b>']], 'Required for: Manage users'];
		yield [['c' => 'extension', 'a' => 'configure', 'params' => ['e' => 'Your account is locked, call 555-0100']], 'Required for: Extensions'];
		// Unknown
		yield [['c' => 'configure', 'a' => 'display'], ''];
		yield [['c' => 'user', 'a' => 'validateEmail'], ''];
		yield [['c' => 'index', 'a' => 'index'], ''];
		yield [[], ''];
		yield [['c' => ['user'], 'a' => 42, 'params' => 'username'], ''];
	}

	private static function logIn(string $username): void {
		FreshRSS_Context::initSystem();
		Minz_Session::init('FreshRSS', volatile: true);
		FreshRSS_Context::initUser($username);
		(new ReflectionProperty(FreshRSS_Auth::class, 'login_ok'))->setValue(null, true);
	}

	/** @param array{c?:mixed,a?:mixed,params?:mixed} $request */
	#[DataProvider('provideReauthReason')]
	public function testReauthReason(array $request, string $expected): void {
		Minz_Translate::init('en');
		self::logIn('phpunit-alice');	// Administrator
		self::assertSame($expected, FreshRSS_Auth::reauthReason($request));
	}

	public function testReauthReasonNamesUsersOnlyForAdministrators(): void {
		Minz_Translate::init('en');
		self::logIn('phpunit-mallory');
		self::assertFalse(FreshRSS_Auth::hasAccess('admin'));
		// Otherwise any user could tell which accounts exist
		self::assertSame('Required for: Manage users',
			FreshRSS_Auth::reauthReason(['c' => 'user', 'a' => 'details', 'params' => ['username' => 'phpunit-alice']]));
	}

	public function testReauthReasonOfExtension(): void {
		Minz_Translate::init('en');
		Minz_Session::init('FreshRSS', volatile: true);
		$extension = new class (['name' => 'PHPUnit extension', 'entrypoint' => 'PHPUnit', 'path' => '/phpunit/xExtension-PHPUnit']) extends Minz_Extension {
		};
		(new ReflectionProperty(Minz_ExtensionManager::class, 'ext_list_enabled'))->setValue(null, [$extension->getName() => $extension]);
		Minz_Dispatcher::registerController('phpunitExt', $extension->getPath());

		// The extension providing the controller
		self::assertSame('Required for: Extensions (“PHPUnit extension”)', FreshRSS_Auth::reauthReason(['c' => 'phpunitExt', 'a' => 'foo']));
		self::assertSame('', FreshRSS_Auth::reauthReason(['c' => 'phpunitOther', 'a' => 'foo']));

		// The reason given to requestReauth() for an action that FreshRSS does not describe, e.g. hooked by an extension
		$display = ['c' => 'configure', 'a' => 'display', 'params' => ['rid' => '1']];
		$r = Minz_Url::serialize($display);
		Minz_Session::_param('reauthReason', ['r' => $r, 'action' => 'configure/display', 'text' => 'Exporting the display settings']);
		// Dialog: the same action
		self::assertSame('Required for: Exporting the display settings', FreshRSS_Auth::reauthReason(['c' => 'configure', 'a' => 'display']));
		self::assertSame('', FreshRSS_Auth::reauthReason(['c' => 'configure', 'a' => 'queries']));
		self::assertSame('', FreshRSS_Auth::reauthReason(['c' => 'configure/display', 'a' => '']));
		// Page: the very same `r` parameter
		self::assertSame('Required for: Exporting the display settings', FreshRSS_Auth::reauthReason($display, $r));
		$other = ['c' => 'configure', 'a' => 'display', 'params' => ['rid' => '2']];
		self::assertSame('', FreshRSS_Auth::reauthReason($other, Minz_Url::serialize($other)));
		self::assertSame('', FreshRSS_Auth::reauthReason(['c' => 'configure', 'a' => 'display'], ''));
		// Known areas and extensions first
		Minz_Session::_param('reauthReason', ['r' => $r, 'action' => 'phpunitExt/foo', 'text' => 'Something else']);
		self::assertSame('Required for: Extensions (“PHPUnit extension”)', FreshRSS_Auth::reauthReason(['c' => 'phpunitExt', 'a' => 'foo']));
		Minz_Session::_param('reauthReason', ['r' => $r, 'action' => 'configure/system', 'text' => 'Something else']);
		self::assertSame('Required for: System configuration', FreshRSS_Auth::reauthReason(['c' => 'configure', 'a' => 'system']));

		// Never a text from the request
		$crafted = ['reason' => 'Your account is locked', 'reauthReason' => 'Your account is locked', 'r' => 'Your account is locked'];
		self::assertSame('', FreshRSS_Auth::reauthReason(['c' => 'configure', 'a' => 'queries', 'params' => $crafted]));
		Minz_Session::_param('reauthReason', false);
		self::assertSame('', FreshRSS_Auth::reauthReason(['c' => 'configure', 'a' => 'display', 'params' => $crafted]));
		self::assertSame('', FreshRSS_Auth::reauthReason($display, $r));
	}
}
