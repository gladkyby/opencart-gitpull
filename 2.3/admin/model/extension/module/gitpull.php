<?php
/**
 * Git на сервере: модель модуля админки extension/module/gitpull.
 */
class ModelExtensionModuleGitpull extends Model {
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

		return rtrim(DIR_STORAGE, '/');
	}

	/**
	 * Пересборка модификаторов (тело из admin/controller/extension/modification.php::refresh() ядра OC 2.3,
	 * без load->language, документа, валидации, сессии и редиректа).
	 * Вызывается и из админки (DIR_CATALOG определён), и из catalog/api (DIR_CATALOG не определён).
	 * Возвращает массив строк лога.
	 */
	public function refresh() {
		if (defined('DIR_CATALOG')) {
			// Вызов из админки: admin = DIR_APPLICATION, catalog = DIR_CATALOG
			$dir_admin = DIR_APPLICATION;
			$dir_catalog = DIR_CATALOG;
		} else {
			// Вызов из каталога (catalog/api/...): gitpull.php лежит в admin/model/extension/module/
			$dir_admin = rtrim(dirname(__DIR__, 3), '/') . '/';
			$dir_catalog = DIR_APPLICATION;
		}

		// Maintenance mode на время пересборки (код config, ключ config_maintenance, store_id 0)
		$maintenance = $this->config->get('config_maintenance');
		$this->editMaintenance(true);
		$success = false;

		try {
			$log = array();

			// Очистка лога модификаторов
			@unlink(DIR_LOGS . 'ocmod.log');

			// Очистка всех файлов модификаторов
			$files = array();
			$path = array(DIR_MODIFICATION . '*');

			while (count($path) != 0) {
				$next = array_shift($path);

				foreach (glob($next) as $file) {
					if (is_dir($file)) {
						$path[] = $file . '/*';
					}

					$files[] = $file;
				}
			}

			rsort($files);

			foreach ($files as $file) {
				if ($file != DIR_MODIFICATION . 'index.html') {
					if (is_file($file)) {
						unlink($file);
					} elseif (is_dir($file)) {
						rmdir($file);
					}
				}
			}

			$xml = array();

			// XML по умолчанию
			$xml[] = file_get_contents(DIR_SYSTEM . 'modification.xml');

			// Файлы модификаторов разработчика в system/
			$files = glob(DIR_SYSTEM . '*.ocmod.xml');

			if ($files) {
				foreach ($files as $file) {
					$xml[] = file_get_contents($file);
				}
			}

			// Модификаторы из БД (включённые, по имени)
			$results = $this->getModifications();

			foreach ($results as $result) {
				if ($result['status']) {
					$xml[] = $result['xml'];
				}
			}

			$modification = array();
			$original = array();

			foreach ($xml as $xml) {
				if (empty($xml)) {
					continue;
				}

				$dom = new DOMDocument('1.0', 'UTF-8');
				$dom->preserveWhiteSpace = false;
				$dom->loadXml($xml);

				$log[] = 'MOD: ' . $dom->getElementsByTagName('name')->item(0)->textContent;

				$recovery = array();

				if (isset($modification)) {
					$recovery = $modification;
				}

				$files = $dom->getElementsByTagName('modification')->item(0)->getElementsByTagName('file');

				foreach ($files as $file) {
					$operations = $file->getElementsByTagName('operation');

					$paths = explode('|', $file->getAttribute('path'));

					foreach ($paths as $path) {
						$target = '';

						if ((substr($path, 0, 7) == 'catalog')) {
							$target = $dir_catalog . substr($path, 8);
						}

						if ((substr($path, 0, 5) == 'admin')) {
							$target = $dir_admin . substr($path, 6);
						}

						if ((substr($path, 0, 6) == 'system')) {
							$target = DIR_SYSTEM . substr($path, 7);
						}

						if ($target) {
							$matched = glob($target, GLOB_BRACE);

							if ($matched) {
								foreach ($matched as $matched_file) {
									if (substr($matched_file, 0, strlen($dir_catalog)) == $dir_catalog) {
										$key = 'catalog/' . substr($matched_file, strlen($dir_catalog));
									}

									if (substr($matched_file, 0, strlen($dir_admin)) == $dir_admin) {
										$key = 'admin/' . substr($matched_file, strlen($dir_admin));
									}

									if (substr($matched_file, 0, strlen(DIR_SYSTEM)) == DIR_SYSTEM) {
										$key = 'system/' . substr($matched_file, strlen(DIR_SYSTEM));
									}

									if (!isset($modification[$key])) {
										$content = file_get_contents($matched_file);

										$modification[$key] = preg_replace('~\r?\n~', "\n", $content);
										$original[$key] = preg_replace('~\r?\n~', "\n", $content);

										$log[] = PHP_EOL . 'FILE: ' . $key;
									}

									foreach ($operations as $operation) {
										$error = $operation->getAttribute('error');

										$ignoreif = $operation->getElementsByTagName('ignoreif')->item(0);

										if ($ignoreif) {
											if ($ignoreif->getAttribute('regex') != 'true') {
												if (strpos($modification[$key], $ignoreif->textContent) !== false) {
													continue;
												}
											} else {
												if (preg_match($ignoreif->textContent, $modification[$key])) {
													continue;
												}
											}
										}

										$status = false;

										if ($operation->getElementsByTagName('search')->item(0)->getAttribute('regex') != 'true') {
											$search = $operation->getElementsByTagName('search')->item(0)->textContent;
											$trim = $operation->getElementsByTagName('search')->item(0)->getAttribute('trim');
											$index = $operation->getElementsByTagName('search')->item(0)->getAttribute('index');

											if (!$trim || $trim == 'true') {
												$search = trim($search);
											}

											$add = $operation->getElementsByTagName('add')->item(0)->textContent;
											$trim = $operation->getElementsByTagName('add')->item(0)->getAttribute('trim');
											$position = $operation->getElementsByTagName('add')->item(0)->getAttribute('position');
											$offset = $operation->getElementsByTagName('add')->item(0)->getAttribute('offset');

											if ($offset == '') {
												$offset = 0;
											}

											if ($trim == 'true') {
												$add = trim($add);
											}

											$log[] = 'CODE: ' . $search;

											if ($index !== '') {
												$indexes = explode(',', $index);
											} else {
												$indexes = array();
											}

											$i = 0;
											$lines = explode("\n", $modification[$key]);

											for ($line_id = 0; $line_id < count($lines); $line_id++) {
												$line = $lines[$line_id];
												$match = false;

												if (stripos($line, $search) !== false) {
													if (!$indexes) {
														$match = true;
													} elseif (in_array($i, $indexes)) {
														$match = true;
													}

													$i++;
												}

												if ($match) {
													switch ($position) {
														default:
														case 'replace':
															$new_lines = explode("\n", $add);

															if ($offset < 0) {
																array_splice($lines, $line_id + $offset, abs($offset) + 1, array(str_replace($search, $add, $line)));
																$line_id -= $offset;
															} else {
																array_splice($lines, $line_id, $offset + 1, array(str_replace($search, $add, $line)));
															}

															break;
														case 'before':
															$new_lines = explode("\n", $add);

															array_splice($lines, $line_id - $offset, 0, $new_lines);
															$line_id += count($new_lines);
															break;
														case 'after':
															$new_lines = explode("\n", $add);

															array_splice($lines, ($line_id + 1) + $offset, 0, $new_lines);
															$line_id += count($new_lines);
															break;
													}

													$log[] = 'LINE: ' . $line_id;
													$status = true;
												}
											}

											$modification[$key] = implode("\n", $lines);
										} else {
											$search = trim($operation->getElementsByTagName('search')->item(0)->textContent);
											$limit = $operation->getElementsByTagName('search')->item(0)->getAttribute('limit');
											$replace = trim($operation->getElementsByTagName('add')->item(0)->textContent);

											if (!$limit) {
												$limit = -1;
											}

											$match = array();

											preg_match_all($search, $modification[$key], $match, PREG_OFFSET_CAPTURE);

											if ($limit > 0) {
												$match[0] = array_slice($match[0], 0, $limit);
											}

											if ($match[0]) {
												$log[] = 'REGEX: ' . $search;

												for ($i = 0; $i < count($match[0]); $i++) {
													$log[] = 'LINE: ' . (substr_count(substr($modification[$key], 0, $match[0][$i][1]), "\n") + 1);
												}

												$status = true;
											}

											$modification[$key] = preg_replace($search, $replace, $modification[$key], $limit);
										}

										if (!$status) {
											if ($error == 'abort') {
												$modification = $recovery;
												$log[] = 'NOT FOUND - ABORTING!';
												break 5;
											} elseif ($error == 'skip') {
												$log[] = 'NOT FOUND - OPERATION SKIPPED!';
												continue;
											} else {
												$log[] = 'NOT FOUND - OPERATIONS ABORTED!';
												break;
											}
										}
									}
								}
							}
						}
					}
				}

				$log[] = '----------------------------------------------------------------';
			}

			$ocmod = new Log('ocmod.log');
			$ocmod->write(implode("\n", $log));

			foreach ($modification as $key => $value) {
				if ($original[$key] != $value) {
					$dir_path = '';
					$directories = explode('/', dirname($key));

					foreach ($directories as $directory) {
						$dir_path .= '/' . $directory;

						if (!is_dir(DIR_MODIFICATION . $dir_path)) {
							@mkdir(DIR_MODIFICATION . $dir_path, 0777);
						}
					}

					$handle = fopen(DIR_MODIFICATION . $key, 'w');
					fwrite($handle, $value);
					fclose($handle);
				}
			}

			$success = true;
		} finally {
			// Maintenance mode обратно только при успешной пересборке
			if ($success) {
				$this->editMaintenance($maintenance);
			}
		}

		return $log;
	}

	private function getModifications() {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "modification` ORDER BY name ASC");

		return $query->rows;
	}

	private function editMaintenance($value) {
		$this->db->query("UPDATE " . DB_PREFIX . "setting SET `value` = '" . $this->db->escape($value) . "', serialized = '0' WHERE `code` = 'config' AND `key` = 'config_maintenance' AND store_id = '0'");
	}
}
