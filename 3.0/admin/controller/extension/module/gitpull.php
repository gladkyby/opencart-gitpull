<?php
class ControllerExtensionModuleGitPull extends Controller {
	private $error = array();

	// Страница модуля: состояние репозитория и кнопки действий
	public function index() {
		$this->load->language('extension/module/gitpull');

		$this->load->model('extension/module/gitpull');

		$this->document->setTitle($this->language->get('heading_title'));

		if (!$this->model_extension_module_gitpull->canRun()) {
			$data['error_warning'] = $this->language->get('error_exec');
		} else {
			$data['error_warning'] = '';
		}

		if (isset($this->session->data['error'])) {
			$data['error_warning'] = $this->session->data['error'];

			unset($this->session->data['error']);
		}

		if (isset($this->session->data['success'])) {
			$data['success'] = $this->session->data['success'];

			unset($this->session->data['success']);
		} else {
			$data['success'] = '';
		}

		$data['breadcrumbs'] = array();

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('text_home'),
			'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'], true)
		);

		$data['breadcrumbs'][] = array(
			'text' => $this->language->get('heading_title'),
			'href' => $this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true)
		);

		$data['branch'] = '';
		$data['commit'] = '';
		$data['behind'] = 0;
		$data['changes'] = array();
		$data['branches'] = array();
		$data['stashes'] = 0;
		$data['rollback'] = false;
		$data['output'] = '';
		$data['output_title'] = '';
		$data['changed_files'] = array();
		$data['php_user'] = $this->model_extension_module_gitpull->getUser();

		if (isset($this->session->data['gitpull_output'])) {
			if ($this->session->data['gitpull_output'] !== '') {
				$data['output'] = $this->session->data['gitpull_output'];
				$data['output_title'] = $this->language->get('text_panel_output');
			}

			unset($this->session->data['gitpull_output']);
		}

		if ($this->model_extension_module_gitpull->canRun()) {
			// Подтягиваем состояние удалённого репозитория (без изменения файлов)
			$this->model_extension_module_gitpull->git('fetch --quiet');

			$data['branch'] = trim($this->model_extension_module_gitpull->git('rev-parse --abbrev-ref HEAD'));
			$data['commit'] = trim($this->model_extension_module_gitpull->git('log -1 --format=%h\ %s'));
			$data['behind'] = (int)trim($this->model_extension_module_gitpull->git('rev-list --count HEAD..@{u}'));

			// Только отслеживаемые файлы: untracked не мешают слиянию и не затрагиваются
			$status = trim($this->model_extension_module_gitpull->git('status --short --untracked-files=no'));

			$data['changes'] = $status ? explode("\n", $status) : array();

			// пути изменённых файлов — для отката одного файла
			$data['changed_files'] = $this->getChangedFiles();

			$data['branches'] = $this->getRemoteBranches();

			$stash = trim($this->model_extension_module_gitpull->git('stash list'));

			$data['stashes'] = $stash ? count(explode("\n", $stash)) : 0;

			// ORIG_HEAD есть после pull/reset — к нему можно откатиться
			$data['rollback'] = trim($this->model_extension_module_gitpull->git('rev-parse -q --verify ORIG_HEAD')) !== '';

			// Просмотр: команды только читают репозиторий, результат выводится под кнопками
			$commands = $this->getShowCommands();

			if (isset($this->request->get['show']) && isset($commands[$this->request->get['show']])) {
				$output = '';

				foreach ($commands[$this->request->get['show']] as $command) {
					$output .= $this->model_extension_module_gitpull->git($command);
				}

				// большой diff обрезается, чтобы не перегружать страницу
				if (strlen($output) > 200000) {
					if (function_exists('mb_strcut')) {
						$output = mb_strcut($output, 0, 200000, 'UTF-8') . "\n…";
					} else {
						$output = substr($output, 0, 200000);

						// не обрезаем многобайтовый символ на границе
						for ($i = 0; $i < 3 && $output !== '' && !preg_match('//u', $output); $i++) {
							$output = substr($output, 0, -1);
						}

						$output .= "\n…";
					}
				}

				$data['output'] = $output !== '' ? $output : $this->language->get('text_empty');
				$data['output_title'] = $this->language->get('button_show_' . $this->request->get['show']);
			}

			// Проверка владельца файлов (не git, только чтение)
			if (isset($this->request->get['show']) && $this->request->get['show'] == 'owner') {
				$data['output'] = $this->formatForeignFiles($this->model_extension_module_gitpull->getForeignFiles());
				$data['output_title'] = $this->language->get('button_owner_check');
			}
		}

		$data['show'] = array();

		foreach (array_keys($this->getShowCommands()) as $command) {
			$data['show'][] = array(
				'name' => $this->language->get('button_show_' . $command),
				'href' => $this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'] . '&show=' . $command, true)
			);
		}

		$data['pull'] = $this->url->link('extension/module/gitpull/pull', 'user_token=' . $this->session->data['user_token'], true);
		$data['discard'] = $this->url->link('extension/module/gitpull/discard', 'user_token=' . $this->session->data['user_token'], true);
		$data['keep'] = $this->url->link('extension/module/gitpull/keep', 'user_token=' . $this->session->data['user_token'], true);
		$data['checkout'] = $this->url->link('extension/module/gitpull/checkout', 'user_token=' . $this->session->data['user_token'], true);
		$data['stash_pop'] = $this->url->link('extension/module/gitpull/stashPop', 'user_token=' . $this->session->data['user_token'], true);
		$data['reset'] = $this->url->link('extension/module/gitpull/rollback', 'user_token=' . $this->session->data['user_token'], true);
		$data['revert'] = $this->url->link('extension/module/gitpull/revert', 'user_token=' . $this->session->data['user_token'], true);
		$data['owner_check'] = $this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'] . '&show=owner', true);
		$data['owner_fix'] = $this->url->link('extension/module/gitpull/owner', 'user_token=' . $this->session->data['user_token'], true);
		$data['modification'] = $this->url->link('marketplace/modification', 'user_token=' . $this->session->data['user_token'], true);
		$data['refresh'] = $this->url->link('marketplace/modification/refresh', 'user_token=' . $this->session->data['user_token'], true);

		$data['header'] = $this->load->controller('common/header');
		$data['column_left'] = $this->load->controller('common/column_left');
		$data['footer'] = $this->load->controller('common/footer');

		$this->response->setOutput($this->load->view('extension/module/gitpull', $data));
	}

	// Обычный git pull (только fast-forward)
	public function pull() {
		if ($this->check()) {
			$this->done($this->pullFastForward());
		}

		$this->response->redirect($this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true));
	}

	// Отклонить локальные правки: они откладываются в stash (можно вернуть через git stash pop), затем pull
	public function discard() {
		if ($this->check()) {
			$output = $this->model_extension_module_gitpull->git('stash push -m ' . escapeshellarg('gitpull ' . date('Y-m-d H:i:s')));
			$output .= $this->pullFastForward();

			$this->done($output);
		}

		$this->response->redirect($this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true));
	}

	// Принять локальные правки: коммит в отдельную ветку server/<дата>, отправка в GitHub, возврат на исходную ветку и pull
	public function keep() {
		if ($this->check()) {
			$origin = trim($this->model_extension_module_gitpull->git('rev-parse --abbrev-ref HEAD'));
			$base = 'server/' . date('Ymd-His');
			$branch = $base;
			$suffix = 2;

			while (trim($this->model_extension_module_gitpull->git('rev-parse --verify --quiet ' . escapeshellarg('refs/heads/' . $branch))) !== '' && $suffix < 1000) {
				$branch = $base . '-' . $suffix;
				$suffix++;
			}

			$author = '-c user.name=' . escapeshellarg($this->user->getUserName()) . ' -c user.email=' . escapeshellarg('gitpull@' . $this->request->server['HTTP_HOST']);

			$output = $this->model_extension_module_gitpull->git('checkout -b ' . escapeshellarg($branch));

			if ($this->hasGitError($output)) {
				$this->fail($output);
			} else {
				$output .= $this->model_extension_module_gitpull->git('add -u');
				$output .= $this->model_extension_module_gitpull->git($author . ' commit -m ' . escapeshellarg('Правки с сервера (' . $this->user->getUserName() . ')'));
				$output .= $this->model_extension_module_gitpull->git('push -u origin ' . escapeshellarg($branch));
				$output .= $this->model_extension_module_gitpull->git('checkout ' . escapeshellarg($origin));
				$output .= $this->pullFastForward();

				$this->done($output, $branch);
			}
		}

		$this->response->redirect($this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true));
	}

	// Переключение на ветку с GitHub (локальная ветка создаётся автоматически) и pull; только без локальных правок
	public function checkout() {
		if ($this->check()) {
			$branch = isset($this->request->post['branch']) ? (string)$this->request->post['branch'] : '';

			if (!in_array($branch, $this->getRemoteBranches(), true)) {
				$this->session->data['error'] = $this->language->get('error_branch');
			} elseif (trim($this->model_extension_module_gitpull->git('status --short --untracked-files=no')) !== '') {
				$this->session->data['error'] = $this->language->get('error_changes');
			} else {
				$before = trim($this->model_extension_module_gitpull->git('rev-parse HEAD'));

				$output = $this->model_extension_module_gitpull->git('checkout ' . escapeshellarg($branch));

				if ($this->hasGitError($output)) {
					$this->fail($output);
				} else {
					$output .= $this->pullFastForward($before);

					$this->done($output);
				}
			}
		}

		$this->response->redirect($this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true));
	}

	// Вернуть последние отложенные правки (git stash pop)
	public function stashPop() {
		if ($this->check()) {
			$this->done($this->model_extension_module_gitpull->git('stash pop'));
		}

		$this->response->redirect($this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true));
	}

	// Откат к состоянию до последнего pull (ORIG_HEAD); --keep сохраняет локальные правки или отказывает при конфликте
	public function rollback() {
		if ($this->check()) {
			$this->done($this->model_extension_module_gitpull->git('reset --keep ORIG_HEAD') . $this->model_extension_module_gitpull->git('log -1 --format=%h\\ %s'));
		}

		$this->response->redirect($this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true));
	}

	// Откатить один изменённый файл к версии из git (git checkout -- файл): когда обновлению мешает один файл
	public function revert() {
		if ($this->check()) {
			$file = isset($this->request->post['file']) ? (string)$this->request->post['file'] : '';

			if (!in_array($file, $this->getChangedFiles(), true)) {
				$this->session->data['error'] = $this->language->get('error_file');
			} else {
				$this->done($this->model_extension_module_gitpull->git('checkout -- ' . escapeshellarg($file)) . sprintf($this->language->get('text_reverted'), $file));
			}
		}

		$this->response->redirect($this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true));
	}

	// Сделать пользователя PHP владельцем файлов сайта (там, где это возможно без root)
	public function owner() {
		if ($this->check()) {
			$result = $this->model_extension_module_gitpull->fixOwner();

			$output = sprintf($this->language->get('text_owner_fixed'), count($result['fixed'])) . "\n";

			foreach (array_slice($result['fixed'], 0, 50) as $file) {
				$output .= '  ' . $file . "\n";
			}

			if (count($result['fixed']) > 50) {
				$output .= "  …\n";
			}

			if ($result['failed']) {
				$output .= "\n" . $this->formatForeignFiles($result['failed']);
			}

			$this->done($output);
		}

		$this->response->redirect($this->url->link('extension/module/gitpull', 'user_token=' . $this->session->data['user_token'], true));
	}

	// Список чужих файлов для вывода: количество, первые 300 строк, команда для root
	private function formatForeignFiles($files) {
		if (!$files) {
			return sprintf($this->language->get('text_owner_ok'), $this->model_extension_module_gitpull->getUser());
		}

		$output = sprintf($this->language->get('text_owner_foreign'), count($files), $this->model_extension_module_gitpull->getUser()) . "\n";

		foreach (array_slice($files, 0, 300) as $file) {
			$output .= '  ' . $file['owner'] . '  ' . ($file['type'] == 'd' ? $file['path'] . '/' : $file['path']) . "\n";
		}

		if (count($files) > 300) {
			$output .= "  …\n";
		}

		return $output . "\n" . $this->language->get('text_owner_command') . "\n" . $this->model_extension_module_gitpull->getOwnerCommand();
	}

	// Пути изменённых отслеживаемых файлов (git status, без неотслеживаемых)
	private function getChangedFiles() {
		$files = array();

		foreach (explode("\n", trim($this->model_extension_module_gitpull->git('-c core.quotePath=false status --porcelain --untracked-files=no'))) as $line) {
			$path = trim(substr($line, 3));

			// переименование: «старый -> новый»
			if (strpos($path, ' -> ') !== false) {
				$path = substr($path, strpos($path, ' -> ') + 4);
			}

			if ($path !== '') {
				$files[] = trim($path, '"');
			}
		}

		return $files;
	}

	// Команды просмотра: ключ => команды git (только чтение)
	private function getShowCommands() {
		return array(
			'status'   => array('status'),
			'log'      => array('log --oneline --decorate -30'),
			'incoming' => array('log --oneline --stat HEAD..@{u}'),
			'diff'     => array('diff --stat', 'diff'),
			'branches' => array('branch -a -vv'),
			'stash'    => array('stash list --format=%gd\\ %cr\\ %gs')
		);
	}

	// Ветки GitHub (origin) без префикса origin/
	private function getRemoteBranches() {
		$branches = array();

		foreach (explode("\n", trim($this->model_extension_module_gitpull->git('branch -r --format=%\\(refname:short\\)'))) as $branch) {
			if (strpos($branch, 'origin/') === 0 && $branch != 'origin/HEAD') {
				$branches[] = substr($branch, 7);
			}
		}

		return $branches;
	}

	// git pull (только fast-forward) и возврат на диск файлов, убранных из репозитория через .gitignore.
	// $before — коммит, с которым сравнивать (по умолчанию текущий HEAD до pull)
	private function pullFastForward($before = '') {
		if (!$before) {
			$before = trim($this->model_extension_module_gitpull->git('rev-parse HEAD'));
		}

		$output = $this->model_extension_module_gitpull->git('pull --ff-only');

		$files = $this->model_extension_module_gitpull->restoreIgnored($before);

		if ($files) {
			// список может быть длинным (например system/storage/vendor) — показываются первые 50 файлов
			$output .= sprintf($this->language->get('text_restored'), count($files)) . "\n" . implode("\n", array_slice($files, 0, 50)) . (count($files) > 50 ? "\n…" : '') . "\n";
		}

		return $output;
	}

	// Проверка прав и метода запроса (действия, меняющие файлы, только через POST)
	private function check() {
		$this->load->language('extension/module/gitpull');

		$this->load->model('extension/module/gitpull');

		if (!$this->user->hasPermission('modify', 'extension/module/gitpull')) {
			$this->session->data['error'] = $this->language->get('error_permission');

			return false;
		}

		if ($this->request->server['REQUEST_METHOD'] != 'POST' || !$this->model_extension_module_gitpull->canRun()) {
			$this->session->data['error'] = $this->language->get('error_exec');

			return false;
		}

		return true;
	}

	// Признак ошибки в выводе git (stdout+stderr)
	private function hasGitError($output) {
		return (bool)preg_match('/(^|\n)\s*(fatal|error):/i', $output);
	}

	// Уведомление сверху — только текст, вывод команд — отдельным блоком ниже
	private function done($output, $branch = '') {
		$this->session->data['success'] = $this->language->get('text_success') . ($branch ? sprintf($this->language->get('text_branch'), $branch) : '');
		$this->session->data['gitpull_output'] = (string)$output;
	}

	// Ошибку git показываем текстом в уведомлении, вывод команд — отдельным блоком ниже
	private function fail($output) {
		$this->session->data['error'] = $this->language->get('error_git');
		$this->session->data['gitpull_output'] = (string)$output;
	}
}
