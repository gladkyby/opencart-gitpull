# Подключение сайта к Git-репозиторию (для пользователя)

Пошаговая инструкция для администратора сервера.

> Важно: модуль работает с Git-репозиторием **самого сайта** (`origin` сайта). Репозиторий `opencart-gitpull` — это только исходники модуля, его не нужно указывать как `origin` сайта.

## 1. Проверьте требования

На сервере должны быть `git` и включённый `shell_exec` у PHP, от которого работает сайт.

```bash
git --version
```

Пользователь PHP — это пользователь процессов PHP-FPM сайта:

```bash
ps -eo user,args | grep -E 'php-fpm.*pool' | grep -v grep
```

Обычно это `www-data`, `fotomaga`, `www` или другой пользователь из вашей панели. Далее он обозначен как `PHP_USER`.

## 2. Убедитесь, что сайт — Git-репозиторий

Перейдите в корень сайта:

```bash
cd /путь/к/сайту
git status
git remote -v
git branch --show-current
```

В `git remote -v` должен быть `origin` с репозиторием сайта, например:

```bash
origin  git@github.com:OWNER/SITE.git (fetch)
origin  git@github.com:OWNER/SITE.git (push)
```

Если сайт ещё не является репозиторием, создайте репозиторий сайта на GitHub и инициализируйте его **только после резервной копии**:

```bash
cd /путь/к/сайту
git init
git branch -M main
git remote add origin git@github.com:OWNER/SITE.git
git add .
git commit -m "Initial snapshot"
git push -u origin main
```

Если на GitHub уже есть история, не перезаписывайте её: сначала клонируйте репозиторий в отдельный каталог, сверьте файлы и переносите сайт на клон.

## 3. Создайте SSH-ключ для пользователя PHP

Ключ должен лежать в домашней папке `PHP_USER`, а не в `/root`. Если ключ `$PHP_HOME/.ssh/opencart_gitpull` уже есть — используйте его, не перезаписывайте. Выполните от `root`:

```bash
PHP_USER=fotomaga
PHP_HOME=$(getent passwd "$PHP_USER" | cut -d: -f6)

install -d -m 700 -o "$PHP_USER" -g "$PHP_USER" "$PHP_HOME/.ssh"

ssh-keygen -t ed25519 -C "opencart-gitpull" -N "" -f "$PHP_HOME/.ssh/opencart_gitpull"

chown "$PHP_USER:$PHP_USER" "$PHP_HOME/.ssh/opencart_gitpull" "$PHP_HOME/.ssh/opencart_gitpull.pub"
chmod 600 "$PHP_HOME/.ssh/opencart_gitpull"
chmod 644 "$PHP_HOME/.ssh/opencart_gitpull.pub"
```

## 4. Добавьте публичный ключ в GitHub

Скопируйте содержимое файла:

```bash
cat "$PHP_HOME/.ssh/opencart_gitpull.pub"
```

В GitHub откройте репозиторий сайта → **Settings → Deploy keys → Add deploy key**:

- Title: например `server PHP fotomaga`;
- Key: вставьте содержимое `.pub`;
- **Allow write access** включайте только если планируете кнопку «Принять локальные правки» (она делает `push` ветки `server/...`). Для обычного `git pull` достаточно read-only ключа.

Если есть доступ к GitHub CLI с правами администратора репозитория, ключ можно добавить командой:

```bash
gh repo deploy-key add "$PHP_HOME/.ssh/opencart_gitpull.pub" \
  --repo OWNER/SITE --title "server PHP $PHP_USER" --allow-write
```

## 5. Настройте SSH для пользователя PHP

Добавьте `github.com` в SSH-конфиг (если файл уже есть — дополните его, не удаляя другие записи):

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

Проверьте, что `origin` сайта указан по SSH-адресу (без токена в URL):

```bash
cd /путь/к/сайту
git remote set-url origin git@github.com:OWNER/SITE.git
```

## 6. Права на файлы сайта

Пользователь PHP должен иметь возможность читать и писать `.git` и файлы, которые обновляет `git pull`.

Лучший вариант — владелец сайта и `.git` совпадает с `PHP_USER`:

```bash
chown -R "$PHP_USER:$PHP_USER" /путь/к/сайту
```

Если менять владельца всего сайта нельзя, разрешите репозиторий в системном Git-конфиге от `root`:

```bash
git config --system --add safe.directory /путь/к/сайту
```

Команда `git config --global` от `root` не поможет: PHP работает от другого пользователя и читает его домашний конфиг.

## 7. Проверьте связь от пользователя PHP

Проверьте `fetch` (ничего не меняет в файлах):

```bash
su -s /bin/sh "$PHP_USER" -c "cd '/путь/к/сайту' && HOME='$PHP_HOME' GIT_TERMINAL_PROMPT=0 git fetch --dry-run"
```

Если нужен `push` (кнопка «Принять локальные правки»), проверьте и его без реальной отправки:

```bash
su -s /bin/sh "$PHP_USER" -c "cd '/путь/к/сайту' && HOME='$PHP_HOME' GIT_TERMINAL_PROMPT=0 git push --dry-run"
```

Успешная проверка — команда завершилась без `fatal`/`Permission denied`/`Host key verification failed`.

## 8. Установите модуль

1. Скопируйте файлы нужной версии из папки `2.1`, `2.3` или `3.0` в корень OpenCart.
2. В админке: **Расширения → Модули** (в OC 2.1: **Дополнения → Модули**).
3. Нажмите **Установить** у модуля **Git Pull** — это добавит права на маршрут модуля вашей группе.
4. Откройте модуль. В состоянии должны быть видны ветка, последний коммит и пользователь PHP.
5. Если в списке «Локальные правки на сервере» есть чужие файлы или ошибки прав — нажмите **«Проверить владельца файлов»**, затем при необходимости **«Исправить владельца файлов»**.

## Частые ошибки

| Ошибка | Причина и решение |
| --- | --- |
| `fatal: detected dubious ownership` | `.git` или корень сайта принадлежит другому пользователю. Сделайте `chown -R PHP_USER:PHP_USER /путь/к/сайту` или добавьте путь в `git config --system --add safe.directory`. |
| `Permission denied (publickey)` | Ключ не найден у `PHP_USER` или не добавлен в Deploy keys репозитория. Проверьте `$PHP_HOME/.ssh/config`, права `600` на ключ и добавленный `.pub` в GitHub. |
| `Host key verification failed` | В `$PHP_HOME/.ssh/known_hosts` нет ключа GitHub. Выполните `ssh-keyscan -H github.com >> "$PHP_HOME/.ssh/known_hosts"`. |
| `shell_exec` недоступна | Функция отключена в `disable_functions` PHP-FPM. Включите её или уберите из списка для пула сайта. |
| `Permission denied` в `.git/objects` / `unable to unlink` | Владелец `.git` не `PHP_USER`. Исправьте владельца или кнопку «Исправить владельца файлов» в модуле; чужие папки исправляются только `chown` от root. |
| `Not possible to fast-forward` | На сервере есть свои коммиты. Используйте «Принять локальные правки» или разберитесь с локальной историей вручную. |
| В выводе `unable to access '/root/.config/git/ignore'` | Git запущен с `HOME=/root`. Модуль сам подставляет домашнюю папку `PHP_USER`; проверьте, что она существует и читаема пользователем. |

После обновления, если менялись `*.ocmod.xml`, нажмите **«Обновить модификаторы»** в модуле или **Расширения → Модификаторы → Обновить**.
