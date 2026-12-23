<?php
/**
 * Git на сервере: модель модуля админки module/gitpull.
 */
class ModelModuleGitpull extends Model {
	// Выполняет git в корне сайта, возвращает stdout+stderr
	public function git($command) {
		putenv('HOME=' . $this->getHome());

		return (string)shell_exec('cd ' . escapeshellarg(dirname(DIR_SYSTEM)) . ' && git ' . $command . ' 2>&1');
	}

	// Доступен ли shell_exec
	public function canRun() {
		return function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', ini_get('disable_functions'))));
	}

	// Пользователь, от которого работает PHP: ему должны принадлежать файлы сайта
	public function getUser() {
		if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
			$user = posix_getpwuid(posix_geteuid());

			if (!empty($user['name'])) {
				return $user['name'];
			}
		}

		return (string)get_current_user();
	}

	/**
	 * Файлы и папки сайта (включая .git), владелец которых не пользователь PHP — обычно после команд от root в консоли.
	 * PHP не может их перезаписать: не сохраняются настройки (например, цвета темы), git pull падает с Permission denied.
	 * @return array элементы: owner, type (f — файл, d — папка, l — ссылка), path (от корня сайта)
	 */
	public function getForeignFiles() {
		$files = array();

		$output = trim((string)shell_exec('cd ' . escapeshellarg(dirname(DIR_SYSTEM)) . ' && find . ! -user ' . escapeshellarg($this->getUser()) . ' -printf ' . escapeshellarg('%u\t%y\t%P\n') . ' 2>/dev/null'));

		foreach ($output ? explode("\n", $output) : array() as $line) {
			$parts = explode("\t", $line, 3);

			if (count($parts) == 3) {
				// у корня сайта find печатает пустой %P — показываем его как '.'
				$files[] = array(
					'owner' => $parts[0],
					'type'  => $parts[1],
					'path'  => $parts[2] !== '' ? $parts[2] : '.'
				);
			}
		}

		return $files;
	}

	/**
	 * Делает пользователя PHP владельцем чужих файлов без root: файл копируется рядом и копия переименовывается поверх
	 * исходного (права и время изменения сохраняются). Нужна запись в папку файла; чужие папки и файлы в них так не исправить —
	 * они возвращаются в failed, для них нужна команда chown от root.
	 * @return array fixed — пути исправленных файлов, failed — оставшиеся элементы getForeignFiles()
	 */
	public function fixOwner() {
		$root = dirname(DIR_SYSTEM) . '/';

		$fixed = array();
		$failed = array();

		foreach ($this->getForeignFiles() as $item) {
			$file = $root . $item['path'];

			if ($item['type'] == 'f' && is_readable($file) && is_writable(dirname($file))) {
				$tmp = dirname($file) . '/.gitpull-owner-' . uniqid();

				$mode = fileperms($file) & 0777;
				$time = filemtime($file);

				if (@copy($file, $tmp)) {
					@chmod($tmp, $mode);
					@touch($tmp, $time);

					if (@rename($tmp, $file)) {
						$fixed[] = $item['path'];

						continue;
					}

					@unlink($tmp);
				}
			}

			$failed[] = $item;
		}

		return array('fixed' => $fixed, 'failed' => $failed);
	}

	// Команда для root, если PHP не может исправить владельца сам (чужие папки)
	public function getOwnerCommand() {
		$user = $this->getUser();
		$group = $user;

		if (function_exists('posix_getgrgid') && function_exists('posix_getegid')) {
			$info = posix_getgrgid(posix_getegid());

			if (!empty($info['name'])) {
				$group = $info['name'];
			}
		}

		return 'find ' . escapeshellarg(dirname(DIR_SYSTEM)) . ' ! -user ' . escapeshellarg($user) . ' -exec chown ' . escapeshellarg($user . ':' . $group) . ' {} +';
	}

	// После pull: файлы, которые пришедшие коммиты убрали из индекса и которые теперь под .gitignore,
	// возвращаются в рабочий каталог из коммита $from (остаются на сервере неотслеживаемыми). Возвращает список файлов.
	public function restoreIgnored($from) {
		$from = escapeshellarg($from);

		$output = trim($this->git('-c core.quotePath=false diff --name-only --diff-filter=D ' . $from . ' HEAD | git -c core.quotePath=false check-ignore --no-index --stdin'));

		$files = $output ? explode("\n", $output) : array();

		if ($files) {
			$paths = implode(' ', array_map('escapeshellarg', $files));

			// checkout кладёт файлы и в индекс — сразу убираем их оттуда
			$this->git('checkout ' . $from . ' -- ' . $paths);
			$this->git('rm --cached --quiet -- ' . $paths);
		}

		return $files;
	}

	// HOME для git: домашняя папка пользователя PHP (там ~/.gitconfig и ~/.ssh), а если она недоступна — system/storage/.
	// С HOME=/root git писал «unable to access '/root/.config/git/ignore': Permission denied»: PHP работает не от root
	private function getHome() {
		if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
			$user = posix_getpwuid(posix_geteuid());

			if (!empty($user['dir']) && @is_dir($user['dir']) && @is_readable($user['dir'])) {
				return $user['dir'];
			}
		}

		// В OC 2.1 нет DIR_STORAGE: хранилище лежит в system/storage
		$storage = rtrim(dirname(DIR_SYSTEM), '/') . '/system/storage';

		if (@is_dir($storage) && @is_readable($storage)) {
			return $storage;
		}

		return sys_get_temp_dir();
	}
}
