<?php
/**
 * Git на сервере: модель модуля Git Pull (admin/controller/extension/module/gitpull).
 * Может подключаться и из других точек входа (например, внешнего деплоя) через require_once.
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

	// Пересборка модификаторов: копия marketplace/modification/refresh (LiveStore 3.0.4.6) без проверки прав и редиректа.
	// Работает и из админки, и из каталога при подключении модели через require_once. Возвращает лог ocmod.
	public function refresh() {
		// Пути админки и каталога: в каталоге DIR_CATALOG не определён, DIR_APPLICATION указывает на catalog/
		if (defined('DIR_CATALOG')) {
			$dir_admin = DIR_APPLICATION;
			$dir_catalog = DIR_CATALOG;
		} else {
			$dir_admin = dirname(__DIR__, 3) . '/';
			$dir_catalog = DIR_APPLICATION;
		}

		// Clear log before refresh modifications
		$handle = fopen(DIR_LOGS . 'ocmod.log', 'w+');
		fclose($handle);

		// Just before files are deleted, if config settings say maintenance mode is off then turn it on
		$maintenance = $this->config->get('config_maintenance');

		$this->editMaintenance(true);

		//Log
		$log = [];

		// Clear all modification files
		$files = [];

		// Make path into an array
		$path = array(DIR_MODIFICATION . '*');

		// While the path array is still populated keep looping through
		while (count($path) != 0) {
			$next = array_shift($path);

			foreach (glob($next) as $file) {
				// If directory add to path array
				if (is_dir($file)) {
					$path[] = $file . '/*';
				}

				// Add the file to the files to be deleted array
				$files[] = $file;
			}
		}

		// Reverse sort the file array
		rsort($files);

		// Clear all modification files
		foreach ($files as $file) {
			if ($file != DIR_MODIFICATION . 'index.html') {
				// If file just delete
				if (is_file($file)) {
					unlink($file);

				// If directory use the remove directory function
				} elseif (is_dir($file)) {
					rmdir($file);
				}
			}
		}

		// Begin
		$xml = [];

		// Load the default modification XML
		$xml[] = file_get_contents(DIR_SYSTEM . 'modification.xml');

		// This is purly for developers so they can run mods directly and have them run without upload after each change.
		$files = glob(DIR_SYSTEM . '*.ocmod.xml');

		if ($files) {
			foreach ($files as $file) {
				$xml[] = file_get_contents($file);
			}
		}

		// Get the default modification file
		$results = $this->getModifications();

		foreach ($results as $result) {
			if ($result['status']) {
				$xml[] = $result['xml'];
			}
		}

		$modification = [];

		foreach ($xml as $xml) {
			if (empty($xml)){
				continue;
			}

			$dom = new DOMDocument('1.0', 'UTF-8');
			$dom->preserveWhiteSpace = false;
			$dom->loadXml($xml);

			// Log
			$log[] = 'MOD: ' . $dom->getElementsByTagName('name')->item(0)->textContent;

			// Wipe the past modification store in the backup array
			$recovery = [];

			// Set the a recovery of the modification code in case we need to use it if an abort attribute is used.
			if (isset($modification)) {
				$recovery = $modification;
			}

                if ($this->config->get('config_theme') == 'default') {
                    $theme = $this->config->get('theme_default_directory');
                } else {
                    $theme = $this->config->get('config_theme');
                }

                $store_id = (int)$this->config->get('config_store_id');

			$files = $dom->getElementsByTagName('modification')->item(0)->getElementsByTagName('file');

			foreach ($files as $file) {
				$operations = $file->getElementsByTagName('operation');

				$files = explode('|', str_replace("\\", '/', $file->getAttribute('path')));

				foreach ($files as $file) {
					$path = '';

					// Get the full path of the files that are going to be used for modification
					if ((substr($file, 0, 7) == 'catalog')) {
						$path = $dir_catalog . substr($file, 8);
					}

					if ((substr($file, 0, 5) == 'admin')) {
						$path = $dir_admin . substr($file, 6);
					}

					if ((substr($file, 0, 6) == 'system')) {
						$path = DIR_SYSTEM . substr($file, 7);
					}

					if ($path) {
						$files = glob($path, GLOB_BRACE);

						if ($files) {
							foreach ($files as $file) {
								// Get the key to be used for the modification cache filename.
								if (substr($file, 0, strlen($dir_catalog)) == $dir_catalog) {
									$key = 'catalog/' . substr($file, strlen($dir_catalog));
								}

								if (substr($file, 0, strlen($dir_admin)) == $dir_admin) {
									$key = 'admin/' . substr($file, strlen($dir_admin));
								}

								if (substr($file, 0, strlen(DIR_SYSTEM)) == DIR_SYSTEM) {
									$key = 'system/' . substr($file, strlen(DIR_SYSTEM));
								}

								// If file contents is not already in the modification array we need to load it.
								if (!isset($modification[$key])) {

                                        $route = substr(mb_strstr($key, 'template'), 9, -5);

                                        $theme_info = $this->getTheme($store_id, $theme, $route);
									
									//https://liveopencart.ru/alexdw

                                        if ($theme_info) {
                                            $content = html_entity_decode($theme_info['code'], ENT_QUOTES, 'UTF-8');
                                        } else if (stristr($key, '/', true) === basename($dir_catalog) && stristr($key, '.twig') != FALSE) {
										$fix_theme = basename(stristr($file, '/template/', true));
										$fix_route = stristr(substr(stristr($key, '/template/'), 10 ), '.twig', true);
										$fix_store_id = (int)$this->config->get('config_store_id');

										$theme_info = $this->getTheme($fix_store_id, $fix_theme, $fix_route);
										$content = $theme_info ? html_entity_decode($theme_info['code']) : file_get_contents($file);
									} else {
                                            $content = file_get_contents($file);
                                        }

									$modification[$key] = preg_replace('~\r?\n~', "\n", $content);
									$original[$key] = preg_replace('~\r?\n~', "\n", $content);

									// Log
									$log[] = PHP_EOL . 'FILE: ' . $key;
								}

								foreach ($operations as $operation) {
									$error = $operation->getAttribute('error');

									// Ignoreif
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

									// Search and replace
									if ($operation->getElementsByTagName('search')->item(0)->getAttribute('regex') != 'true') {
										// Search
										$search = $operation->getElementsByTagName('search')->item(0)->textContent;
										$trim = $operation->getElementsByTagName('search')->item(0)->getAttribute('trim');
										$index = $operation->getElementsByTagName('search')->item(0)->getAttribute('index');

										// Trim line if no trim attribute is set or is set to true.
										if (!$trim || $trim == 'true') {
											$search = trim($search);
										}

										// Add
										$add = $operation->getElementsByTagName('add')->item(0)->textContent;
										$trim = $operation->getElementsByTagName('add')->item(0)->getAttribute('trim');
										$position = $operation->getElementsByTagName('add')->item(0)->getAttribute('position');
										$offset = $operation->getElementsByTagName('add')->item(0)->getAttribute('offset');

										if ($offset == '') {
											$offset = 0;
										}

										// Trim line if is set to true.
										if ($trim == 'true') {
											$add = trim($add);
										}

										// Log
										$log[] = 'CODE: ' . $search;

										// Check if using indexes
										if ($index !== '') {
											$indexes = explode(',', $index);
										} else {
											$indexes = [];
										}

										// Get all the matches
										$i = 0;

										$lines = explode("\n", $modification[$key]);

										for ($line_id = 0; $line_id < count($lines); $line_id++) {
											$line = $lines[$line_id];

											// Status
											$match = false;

											// Check to see if the line matches the search code.
											if (stripos($line, $search) !== false) {
												// If indexes are not used then just set the found status to true.
												if (!$indexes) {
													$match = true;
												} elseif (in_array($i, $indexes)) {
													$match = true;
												}

												$i++;
											}

											// Now for replacing or adding to the matched elements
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

												// Log
												$log[] = 'LINE: ' . $line_id;

												$status = true;
											}
										}

										$modification[$key] = implode("\n", $lines);
									} else {
										$search = trim($operation->getElementsByTagName('search')->item(0)->textContent);
										$limit = $operation->getElementsByTagName('search')->item(0)->getAttribute('limit');
										$replace = trim($operation->getElementsByTagName('add')->item(0)->textContent);

										// Limit
										if (!$limit) {
											$limit = -1;
										}

										// Log
										$match = [];

										preg_match_all($search, $modification[$key], $match, PREG_OFFSET_CAPTURE);

										// Remove part of the the result if a limit is set.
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

										// Make the modification
										$modification[$key] = preg_replace($search, $replace, $modification[$key], $limit);
									}

									if (!$status) {
										// Abort applying this modification completely.
										if ($error == 'abort') {
											$modification = $recovery;
											// Log
											$log[] = 'NOT FOUND - ABORTING!';
											break 5;
										}
										// Skip current operation or break
										elseif ($error == 'skip') {
											// Log
											$log[] = 'NOT FOUND - OPERATION SKIPPED!';
											continue;
										}
										// Break current operations
										else {
											// Log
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

			// Log
			$log[] = '----------------------------------------------------------------';
		}

		// Log
		$ocmod = new Log('ocmod.log');
		$ocmod->write(implode("\n", $log));

		// Write all modification files
		foreach ($modification as $key => $value) {
			// Only create a file if there are changes
			if ($original[$key] != $value) {
				$path = '';

				$directories = explode('/', dirname($key));

				foreach ($directories as $directory) {
					$path = $path . '/' . $directory;

					if (!is_dir(DIR_MODIFICATION . $path)) {
						@mkdir(DIR_MODIFICATION . $path, 0777);
					}
				}

				$handle = fopen(DIR_MODIFICATION . $key, 'w');

				fwrite($handle, $value);

				fclose($handle);
			}
		}

		// Maintance mode back to original settings
		$this->editMaintenance($maintenance);

		return $log;
	}

	// Как admin/model/setting/modification::getModifications() (сортировка по умолчанию — name ASC)
	private function getModifications() {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "modification` ORDER BY name ASC");

		return $query->rows;
	}

	// Как admin/model/design/theme::getTheme() — правки шаблонов из редактора тем
	private function getTheme($store_id, $theme, $route) {
		$query = $this->db->query("SELECT * FROM `" . DB_PREFIX . "theme` WHERE store_id = '" . (int)$store_id . "' AND theme = '" . $this->db->escape($theme) . "' AND route = '" . $this->db->escape($route) . "'");

		return $query->row;
	}

	// Как admin/model/setting/setting::editSettingValue('config', 'config_maintenance', ...)
	private function editMaintenance($value) {
		$this->db->query("UPDATE " . DB_PREFIX . "setting SET `value` = '" . $this->db->escape($value) . "', serialized = '0' WHERE `code` = 'config' AND `key` = 'config_maintenance' AND store_id = '0'");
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
}
