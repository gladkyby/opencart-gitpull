# Подключение сайта к Git-репозиторию (для агента)

Инструкция для AI/автоматизации, которая настраивает модуль Git Pull на сервере. Действуй неинтерактивно, ничего не сохраняй в репозиторий и не выводи приватные ключи в чат/логи.

> Модуль работает с Git-репозиторием **сайта** (`origin` сайта). Репозиторий `opencart-gitpull` — только исходники модуля; не используй его как `origin` сайта.

## 0. Правила безопасности

- Не класть приватный SSH-ключ в `/root`, в репозиторий, в `/tmp` с широкими правами или в переменные, которые попадут в лог.
- Не использовать HTTPS-remote с токеном в URL; для сайта — SSH deploy key.
- Не отключать проверку `known_hosts` (`StrictHostKeyChecking=no` не нужен): добавь ключ GitHub в `known_hosts`.
- Не выполнять `git pull`/`push` от `root`, если PHP работает от другого пользователя: проверка от root даёт ложный результат и портит владельцев файлов.
- Если у агента нет root или прав администратора GitHub — подготовь точные команды/публичный ключ и остановись с запросом к владельцу; не подменяй доступы.

## 1. Собери факты о сайте

```bash
SITE=/путь/к/сайту
cd "$SITE"
php -v | head -1
git status --short --branch
git remote -v
git branch --show-current
ps -eo user,args | grep -E 'php-fpm.*pool' | grep -v grep
```

Зафиксируй:
- `SITE` — абсолютный путь корня OpenCart (где лежат `admin/` и `system/`);
- `PHP_USER` — пользователь PHP-FPM этого пула;
- `origin` — репозиторий сайта; если remote нет, его нужно создать/настроить;
- текущую ветку сайта (обычно `main`, `master` или `new-site`).

Проверь `shell_exec` в PHP-FPM-пуле (CLI может отличаться от FPM; надёжнее — открыть страницу модуля или посмотреть `php_admin_value[disable_functions]` в конфиге пула):

```bash
php -r 'echo function_exists("shell_exec") && !in_array("shell_exec", array_map("trim", explode(",", ini_get("disable_functions")))) ? "shell_exec OK\n" : "shell_exec DISABLED\n";'
```

## 2. Настрой SSH-ключ пользователя PHP

Выполняй от `root`:

Если ключ `$PHP_HOME/.ssh/opencart_gitpull` уже существует, не перезаписывай его без необходимости — используй существующий.

```bash
PHP_USER=fotomaga
PHP_HOME=$(getent passwd "$PHP_USER" | cut -d: -f6)

install -d -m 700 -o "$PHP_USER" -g "$PHP_USER" "$PHP_HOME/.ssh"
ssh-keygen -t ed25519 -C "opencart-gitpull" -N "" -f "$PHP_HOME/.ssh/opencart_gitpull"
chown "$PHP_USER:$PHP_USER" "$PHP_HOME/.ssh/opencart_gitpull" "$PHP_HOME/.ssh/opencart_gitpull.pub"
chmod 600 "$PHP_HOME/.ssh/opencart_gitpull"
chmod 644 "$PHP_HOME/.ssh/opencart_gitpull.pub"
```

Добавь (или аккуратно допиши) конфиг SSH для `PHP_USER`:

```bash
cat >> "$PHP_HOME/.ssh/config" <<EOF
Host github.com
  IdentityFile $PHP_HOME/.ssh/opencart_gitpull
  IdentitiesOnly yes
  BatchMode yes
EOF

ssh-keyscan -H github.com >> "$PHP_HOME/.ssh/known_hosts"
chown -R "$PHP_USER:$PHP_USER" "$PHP_HOME/.ssh"
chmod 600 "$PHP_HOME/.ssh/config" "$PHP_HOME/.ssh/known_hosts"
```

Если `$PHP_HOME/.ssh/config` уже существует, не затирай его — добавь только блок `Host github.com` с нужным `IdentityFile`.

## 3. Добавь deploy key в GitHub

Публичный ключ:

```bash
cat "$PHP_HOME/.ssh/opencart_gitpull.pub"
```

Вариант через GitHub CLI с правами администратора репозитория:

```bash
gh repo deploy-key add "$PHP_HOME/.ssh/opencart_gitpull.pub" \
  --repo OWNER/SITE \
  --title "server PHP $PHP_USER" \
  --allow-write
```

`--allow-write` нужен, только если планируется кнопка «Принять локальные правки» (push ветки `server/...`). Если достаточно `pull` — добавь ключ без `--allow-write` (read-only).

Через GitHub API:

```bash
gh api --method POST repos/OWNER/SITE/keys \
  -f title="server PHP $PHP_USER" \
  -F key="@$PHP_HOME/.ssh/opencart_gitpull.pub" \
  -F read_only=false
```

Если `gh` не авторизован или нет прав администратора — не пытайся обойти: передай владельцу публичный ключ и попроси добавить его в **Settings → Deploy keys**.

## 4. Настрой origin и владельца файлов

```bash
cd "$SITE"
git remote set-url origin git@github.com:OWNER/SITE.git
chown -R "$PHP_USER:$PHP_USER" "$SITE"
```

Если менять владельца всего сайта нельзя:

```bash
git config --system --add safe.directory "$SITE"
```

Важно: `git config --global` от `root` пишет в `/root/.gitconfig` и не действует на `PHP_USER`; нужен либо `--system`, либо конфиг самого `PHP_USER`.

## 5. Проверь связь от пользователя PHP

Только от `PHP_USER`, не от root:

```bash
su -s /bin/sh "$PHP_USER" -c "cd '$SITE' && HOME='$PHP_HOME' GIT_TERMINAL_PROMPT=0 git fetch --dry-run"
```

Для проверки записи (если включён write deploy key):

```bash
su -s /bin/sh "$PHP_USER" -c "cd '$SITE' && HOME='$PHP_HOME' GIT_TERMINAL_PROMPT=0 git push --dry-run"
```

Ожидаемый результат: код выхода `0`, нет `fatal`, `Permission denied`, `Host key verification failed`, `dubious ownership`.

Дополнительная проверка:

```bash
su -s /bin/sh "$PHP_USER" -c "cd '$SITE' && HOME='$PHP_HOME' git status --short --branch && git remote -v"
```

## 6. Установи модуль

1. Определи версию OpenCart по `index.php` (`VERSION`) и скопируй файлы из соответствующей папки репозитория `opencart-gitpull`:
   - `2.1/` → `admin/controller/module/...`, `admin/language/russian/module/...`;
   - `2.3/` — пути `extension/module`, язык `ru-ru`, шаблон `.tpl`;
   - `3.0/` — пути `extension/module`, язык `ru-ru`, шаблон `.twig`.
2. Проверь синтаксис скопированных PHP-файлов: `php -l`.
3. В админке: **Расширения → Модули** → **Git Pull** → **Установить** (это добавит права `access`/`modify` на маршрут модуля группе текущего администратора).
4. Открой страницу модуля и убедись, что состояние репозитория читается:
   - ветка и последний коммит не содержат `fatal`;
   - пользователь PHP — `PHP_USER`;
   - список локальных правок соответствует `git status`.
5. Если в модуле есть чужие файлы — предложи владельцу нажать «Проверить владельца файлов» и «Исправить владельца файлов»; чужие папки исправляются только `chown` от root.

## 7. Что проверить в конце

- `git fetch --dry-run` от `PHP_USER` проходит;
- `git status` показывает ожидаемую ветку и отсутствие лишних правок;
- в `origin` нет токенов/паролей в URL;
- приватный ключ не попал в git-репозиторий, `/tmp` и логи;
- у группы администраторов есть права на страницу модуля, у остальных — нет;
- при изменении `system/*.ocmod.xml` после pull пересобраны модификаторы.

## 8. Частые ошибки и действия агента

| Симптом | Действие |
| --- | --- |
| `detected dubious ownership` | `chown -R PHP_USER:PHP_USER SITE` или `git config --system --add safe.directory SITE`. |
| `Permission denied (publickey)` | Проверить ключ в `$PHP_HOME/.ssh`, `config`, права `600`; проверить, что `deploy key` добавлен именно в репозиторий сайта. |
| `Host key verification failed` | Добавить ключ GitHub в `$PHP_HOME/.ssh/known_hosts`; не отключать проверку хоста. |
| `shell_exec DISABLED` | Сообщить владельцу: нужно разрешить `shell_exec` для PHP-FPM пула сайта; без этого модуль не работает. |
| `fatal: Not possible to fast-forward` | Не делать force-push. Объяснить: на сервере локальные коммиты; использовать «Принять локальные правки» или разбирать историю вручную. |
| `Permission denied` на `.git/objects` | Исправить владельца `.git`/сайта от root; затем нажать «Проверить владельца файлов» в модуле. |

## 9. Формат отчёта после настройки

Кратко сообщи:
- `SITE`, `PHP_USER`, версия OpenCart, ветка и remote;
- какие действия выполнены (ключ создан/добавлен, права исправлены, модуль установлен);
- результат `fetch --dry-run` и `push --dry-run` (без вывода секретов);
- что осталось сделать владельцу (например, добавить deploy key через GitHub UI или выдать права группе).
