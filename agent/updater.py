# Самообновление агента и работа с git
import os  # окружение
import pathlib  # пути
import re  # разбор вывода apt
import shutil  # поиск dpkg/rpm/apk
import subprocess  # внешние команды
import sys  # определение Windows
import time  # таймеры
try:
    from .runtime import _log, _get_verify, _request_with_retry, apt_prefix, apt_env
except ImportError:
    from runtime import _log, _get_verify, _request_with_retry, apt_prefix, apt_env


# Строка `apt list --upgradable`: package/suite[,suite] version arch [...].
# После `/` идёт НЕ версия, а репозиторий/сюит (bookworm, oldstable-security) —
# версия лежит вторым полем. Прежний разбор брал сюит как версию, и в UI
# «Новая версия» показывала «oldstable-security».
APT_LIST_LINE_RE = re.compile(
    r'^([A-Za-z0-9][A-Za-z0-9+._:@-]*)/\S+\s+(\S+)\s+\S+'
)


class UpdaterMixin:
    # Сколько ждём `apt-get update`. Раньше было 60 с, и на медленном зеркале
    # проверка просто обрывалась таймаутом.
    APT_UPDATE_TIMEOUT = 90

    def refresh_apt_lists_if_stale(self, max_age: int = 180) -> bool:
        """Обновить индексы apt перед установкой, если они давно не обновлялись.

        Между «Проверить обновления» и установкой репозиторий успевает
        переиндексироваться: старые версии пакетов исчезают, и apt получает
        404 Not Found. Перед install обновляем списки (не чаще раза в max_age
        секунд), иначе повторяется ошибка вида «Failed to fetch ... 404».
        """
        now = time.time()
        if now - float(getattr(self, '_apt_lists_refreshed_at', 0) or 0) < max_age:
            return True
        try:
            res = subprocess.run(
                [*apt_prefix(), 'apt-get', 'update'],
                capture_output=True,
                text=True,
                timeout=self.APT_UPDATE_TIMEOUT,
                check=False,
                env=apt_env(),
            )
            if res.returncode == 0:
                self._apt_lists_refreshed_at = now
                _log("apt lists refreshed before install")
                return True
            _log(f"apt-get update before install failed: {self._apt_error_line(res)}")
        except subprocess.TimeoutExpired:
            _log(f"apt-get update before install: таймаут {self.APT_UPDATE_TIMEOUT} с")
        except FileNotFoundError:
            _log("apt-get not found before install")
        except Exception as e:
            _log(f"apt-get update before install exception: {e}")
        return False

    def _apt_error_line(self, proc) -> str:
        """Короткая причина сбоя apt — её панель показывает в UI.

        Полотно вывода apt уходит в лог, а в отчёт — одна строка: иначе
        предупреждение на странице превращается в километр текста.
        """
        stderr = getattr(proc, 'stderr', '') or ''
        stdout = getattr(proc, 'stdout', '') or ''
        for stream in (stderr, stdout):
            for line in stream.splitlines():
                line = line.strip()
                if line.startswith(('E:', 'Err:')):
                    return line[:300]
        tail = stderr.strip().splitlines() or stdout.strip().splitlines()
        return tail[-1][:300] if tail else 'apt завершился с ошибкой'

    def _installed_versions(self) -> dict:
        """Установленные версии всех пакетов одним вызовом dpkg-query.

        Раньше на каждый пакет шёл отдельный ``apt-cache show``, а он отдаёт
        версию-кандидат из репозитория. В колонке «Текущая версия» из-за
        этого стояла та же новая версия, что и в «Новой».
        """
        versions = {}
        try:
            res = subprocess.run(
                ['dpkg-query', '-W', '-f=${Package}\t${Version}\n'],
                capture_output=True,
                text=True,
                timeout=20,
                check=False,
            )
            if res.returncode == 0:
                for line in (res.stdout or '').splitlines():
                    parts = line.split('\t')
                    if len(parts) == 2 and parts[0].strip():
                        versions[parts[0].strip()] = parts[1].strip()
            else:
                _log(f'dpkg-query failed: {(res.stderr or "")[:200]}')
        except Exception as e:
            _log(f'dpkg-query exception: {e}')
        return versions

    def collect_installed_packages(self) -> dict:
        """Список установленных пакетов/программ с версиями.

        Linux: dpkg-query (Debian/Ubuntu), rpm (RHEL/Fedora), apk (Alpine).
        Windows: ключи Uninstall в реестре (установленные программы).
        Возвращает {'packages': [...], 'manager': ..., 'error': ...}.
        """
        packages = []
        manager = ''
        error = ''

        try:
            if sys.platform.startswith('win'):
                manager = 'registry'
                try:
                    import winreg
                except ImportError:
                    return {'packages': [], 'manager': manager,
                            'error': 'winreg недоступен на этой Windows'}
                seen = set()
                locations = [
                    (winreg.HKEY_LOCAL_MACHINE, r'SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall'),
                    (winreg.HKEY_LOCAL_MACHINE, r'SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Uninstall'),
                    (winreg.HKEY_CURRENT_USER, r'SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall'),
                ]
                for root, path in locations:
                    try:
                        key = winreg.OpenKey(root, path)
                    except OSError:
                        continue
                    try:
                        index = 0
                        while True:
                            try:
                                sub_name = winreg.EnumKey(key, index)
                            except OSError:
                                break
                            index += 1
                            sub_key = None
                            try:
                                sub_key = winreg.OpenKey(key, sub_name)
                                values = {}
                                for value_name in ('DisplayName', 'DisplayVersion', 'Publisher', 'SystemComponent'):
                                    try:
                                        values[value_name] = winreg.QueryValueEx(sub_key, value_name)[0]
                                    except OSError:
                                        pass
                                display = str(values.get('DisplayName') or '').strip()
                                if not display or str(values.get('SystemComponent') or '0') == '1':
                                    continue
                                version = str(values.get('DisplayVersion') or '').strip()
                                marker = display.lower() + '|' + version.lower()
                                if marker in seen:
                                    continue
                                seen.add(marker)
                                packages.append({
                                    'name': display,
                                    'version': version,
                                    'arch': '',
                                    'publisher': str(values.get('Publisher') or ''),
                                    'source': 'registry',
                                })
                            except OSError:
                                pass
                            finally:
                                if sub_key is not None:
                                    try:
                                        winreg.CloseKey(sub_key)
                                    except OSError:
                                        pass
                    finally:
                        try:
                            winreg.CloseKey(key)
                        except OSError:
                            pass
            elif shutil.which('dpkg-query'):
                manager = 'dpkg'
                result = subprocess.run(
                    ['dpkg-query', '-W', '-f=${Package}\t${Version}\t${Architecture}\t${Status}\n'],
                    capture_output=True, text=True, timeout=30, check=False,
                )
                if result.returncode != 0:
                    error = (result.stderr or 'dpkg-query завершился с ошибкой')[:300]
                else:
                    for line in (result.stdout or '').splitlines():
                        parts = line.split('\t')
                        if len(parts) != 4:
                            continue
                        name, version, arch, status = (p.strip() for p in parts)
                        if not name or status != 'install ok installed':
                            continue
                        packages.append({
                            'name': name,
                            'version': version,
                            'arch': arch,
                            'source': 'dpkg',
                        })
            elif shutil.which('rpm'):
                manager = 'rpm'
                result = subprocess.run(
                    ['rpm', '-qa', '--qf', '%{NAME}\t%{VERSION}-%{RELEASE}\t%{ARCH}\n'],
                    capture_output=True, text=True, timeout=30, check=False,
                )
                if result.returncode != 0:
                    error = (result.stderr or 'rpm завершился с ошибкой')[:300]
                else:
                    for line in (result.stdout or '').splitlines():
                        parts = line.split('\t')
                        if len(parts) < 3:
                            continue
                        name, version, arch = (p.strip() for p in parts[:3])
                        if name:
                            packages.append({
                                'name': name,
                                'version': version,
                                'arch': arch,
                                'source': 'rpm',
                            })
            elif shutil.which('apk'):
                manager = 'apk'
                result = subprocess.run(
                    ['apk', 'info', '-v'], capture_output=True, text=True, timeout=30, check=False,
                )
                if result.returncode != 0:
                    error = (result.stderr or 'apk завершился с ошибкой')[:300]
                else:
                    for line in (result.stdout or '').splitlines():
                        line = line.strip()
                        if not line or line.startswith('WARNING:'):
                            continue
                        parts = line.rsplit('-', 2)
                        if len(parts) == 3 and parts[1][:1].isdigit():
                            name, version = parts[0], parts[1] + '-' + parts[2]
                        else:
                            name, version = line, ''
                        packages.append({
                            'name': name,
                            'version': version,
                            'arch': '',
                            'source': 'apk',
                        })
            else:
                error = 'Не найден менеджер пакетов: dpkg-query, rpm или apk отсутствуют'
        except subprocess.TimeoutExpired:
            error = 'Сбор списка установленных пакетов: таймаут'
        except Exception as e:
            error = f'Сбор списка установленных пакетов: {e}'

        packages.sort(key=lambda p: str(p.get('name') or '').lower())
        if len(packages) > 10000:
            packages = packages[:10000]
        _log(f"Collected {len(packages)} installed packages via {manager or 'none'}"
             + (f", error: {error}" if error else ""))
        return {'packages': packages, 'manager': manager, 'error': error}

    def send_installed_packages(self, result: dict) -> bool:
        data = {
            'node_name': self.node_name,
            'os_info': self.get_os_info(),
            'packages': result.get('packages') or [],
            'manager': result.get('manager') or '',
            'error': result.get('error') or '',
        }
        try:
            resp = _request_with_retry(
                "POST",
                f"{self.master_url}/api/updates.php?action=packages-report",
                json=data,
                headers=self.headers,
                verify=_get_verify(),
                timeout=60,
            )
            if resp and resp.status_code in (200, 201):
                _log(f"Installed packages sent: {len(data['packages'])}", level="debug")
                return True
            _log(f"Failed to send installed packages: status={resp.status_code if resp else 'no response'}",
                 level="error")
        except Exception as e:
            _log(f"Exception sending installed packages: {e}", level="error")
        return False

    def auto_update_packages(self, security_only: bool = False):
        """Автообновление: проверить пакеты, установить доступные, отчитаться.

        Вызывается командой панели `auto-update-packages` по расписанию.
        Проверка и установка идут в одном обработчике, поэтому панели не нужно
        держать промежуточное состояние между двумя запросами агента.
        Возвращает (ok, error_text).
        """
        _log('=== AUTO-UPDATE-PACKAGES START ===')
        updates = self.check_updates()
        check_error = (getattr(self, 'last_updates_error', '') or '').strip()
        self.send_updates(updates, self.get_os_info(), check_error)

        if security_only:
            updates = [u for u in updates if (u.get('priority') or '') == 'security']

        if not updates:
            if check_error:
                _log(f'Auto-updates: check failed: {check_error}')
                return False, f'Проверка обновлений не удалась: {check_error}'
            _log('Auto-updates: nothing to install')
            return True, ''

        safe = []
        for update in updates:
            name = str(update.get('package') or '').strip()
            if re.match(r'^[a-zA-Z0-9][a-zA-Z0-9+._:-]*$', name):
                if name not in safe:
                    safe.append(name)
            else:
                _log(f'Auto-updates: skip unsafe package name: {name}')
        if not safe:
            return True, ''

        self.refresh_apt_lists_if_stale()
        ok_all = True
        try:
            _log(f'Auto-updates: installing {len(safe)} package(s): ' + ', '.join(safe))
            timeout = min(3600, max(300, 60 * len(safe)))
            result = subprocess.run(
                [
                    *apt_prefix(), 'apt-get', 'install', '-y', *self.APT_INSTALL_OPTS, *safe,
                ],
                capture_output=True,
                text=True,
                timeout=timeout,
                check=False,
                env=apt_env(DEBIAN_FRONTEND='noninteractive'),
            )
            if result.returncode == 0:
                for package in safe:
                    installed_version = ''
                    try:
                        qr = subprocess.run(
                            ['dpkg-query', '-W', '-f=${Version}', package],
                            capture_output=True, text=True, timeout=5, check=False,
                        )
                        if qr.returncode == 0:
                            installed_version = (qr.stdout or '').strip()
                    except Exception:
                        pass
                    msg = f'Package {package} updated successfully'
                    if installed_version:
                        msg += f' to {installed_version}'
                    self.report_update_result(package, True, installed_version, msg)
            else:
                err_tail = (result.stderr or result.stdout or '')[-800:]
                _log(f'Auto-updates: batch apt-get failed: {err_tail}')
                for package in safe:
                    success, version, error_message = self.install_update(package)
                    ok_all = ok_all and success
                    if success:
                        msg = f'Package {package} updated successfully'
                        if version:
                            msg += f' to {version}'
                    else:
                        msg = f'Failed to install {package}' + (f': {error_message}' if error_message else '')
                    self.report_update_result(package, success, version or '', msg)
        except subprocess.TimeoutExpired:
            ok_all = False
            for package in safe:
                self.report_update_result(package, False, '', f'Timeout installing {package} (auto-update)')
        except Exception as e:
            ok_all = False
            _log(f'Auto-updates: exception: {e}')
            for package in safe:
                self.report_update_result(package, False, '', str(e)[:400])
        _log('=== AUTO-UPDATE-PACKAGES END ===')
        return ok_all, ('' if ok_all else 'Не все пакеты удалось установить')

    def _security_packages(self, names) -> set:
        """Пакеты, кандидат которых приходит из security-репозитория.

        Один вызов ``apt-cache policy`` на весь список: per-package вызовы
        на сотне пакетов легко переваливали за минуту, а панель считает
        зависшую проверку таймаутом.
        """
        if not names:
            return set()
        found = set()
        try:
            res = subprocess.run(
                [*apt_prefix(), 'apt-cache', 'policy', *names],
                capture_output=True,
                text=True,
                timeout=60,
                check=False,
                env=apt_env(),
            )
        except Exception as e:
            _log(f'apt-cache policy exception: {e}')
            return found
        # Формат: строка без отступа — имя пакета с двоеточием, ниже с
        # отступом идут версии и строки репозиториев (там и виден security).
        current = ''
        for line in (res.stdout or '').splitlines():
            if line and not line[0].isspace():
                current = line.split(':', 1)[0].strip()
                continue
            if current and 'security' in line.lower():
                found.add(current)
        return found

    def check_updates(self):
        # Проверка доступных обновлений через apt для Debian/Ubuntu.
        #
        # Сбой `apt-get update` больше НЕ обнуляет результат: чаще всего он
        # означает лишь устаревшие индексы (например, сторонний репозиторий
        # перестал публиковать релиз), а `apt list --upgradable` по ним всё
        # равно перечисляет пакеты. Причина уходит в отчёт (check_error),
        # чтобы панель не показывала «0 обновлений» молча.
        #
        # apt запускаем с LC_ALL=C: иначе на ноде с русской локалью вывод
        # локализован («[может быть обновлён с: …]»), и разбор списка молча
        # давал 0 обновлений — ровно это было на Home Assistant.
        self.last_updates_error = ''
        updates = []

        try:
            _log("Updating package list...")
            update_result = subprocess.run(
                [*apt_prefix(), 'apt-get', 'update'],
                capture_output=True,
                text=True,
                timeout=self.APT_UPDATE_TIMEOUT,
                check=False,
                env=apt_env(),
            )
            if update_result.returncode != 0:
                self.last_updates_error = self._apt_error_line(update_result)
                _log(f"apt-get update failed ({update_result.returncode}): {self.last_updates_error}")
            else:
                self._apt_lists_refreshed_at = time.time()
        except subprocess.TimeoutExpired:
            self.last_updates_error = f'apt-get update: таймаут {self.APT_UPDATE_TIMEOUT} с'
            _log(self.last_updates_error)
        except FileNotFoundError:
            self.last_updates_error = 'apt/apt-get не найден на ноде'
            _log("apt/apt-get not found, skipping update check")
            return updates
        except Exception as e:
            self.last_updates_error = f'apt-get update: {e}'
            _log(f"Error checking updates: {e}")

        parsed = []
        try:
            _log("Checking for upgradable packages...")
            result = subprocess.run(
                [*apt_prefix(), 'apt', 'list', '--upgradable'],
                capture_output=True,
                text=True,
                timeout=60,
                check=False,
                env=apt_env(),
            )
            if result.returncode != 0:
                if not self.last_updates_error:
                    self.last_updates_error = self._apt_error_line(result)
                _log(f"apt list failed: {(result.stderr or '')[:200]}")
                return updates

            # Формат строки: package/suite[,suite] version arch [upgradable from: old]. 
            # Локаль не важна: с LC_ALL=C вывод всегда английский, а маркер в
            # квадратных скобках не проверяем — `--upgradable` и так перечисляет
            # только обновляемые пакеты.
            for line in (result.stdout or '').splitlines():
                line = line.strip()
                if not line or not line[0].isalnum():
                    continue
                m = APT_LIST_LINE_RE.match(line)
                if not m:
                    continue
                pkg_name = m.group(1).strip()
                new_version = m.group(2).strip().split(',', 1)[0]
                if pkg_name and new_version:
                    parsed.append((pkg_name, new_version))
        except subprocess.TimeoutExpired:
            if not self.last_updates_error:
                self.last_updates_error = 'apt list --upgradable: таймаут 60 с'
            _log(self.last_updates_error)
        except Exception as e:
            if not self.last_updates_error:
                self.last_updates_error = f'apt list: {e}'
            _log(f"Error listing updates: {e}")

        if parsed:
            installed = self._installed_versions()
            security = self._security_packages([name for name, _ in parsed])
            for pkg_name, new_version in parsed:
                updates.append({
                    'package': pkg_name,
                    'current_version': installed.get(pkg_name, 'Unknown'),
                    'new_version': new_version,
                    'priority': 'security' if pkg_name in security else 'normal',
                    'node_id': None,  # Будет заполнено при отправке
                    'node_name': self.node_name,
                })

        _log(f"Found {len(updates)} available updates"
             + (f", ошибка проверки: {self.last_updates_error}" if self.last_updates_error else ""))
        return updates


    # Опции apt-get для неинтерактивной установки. Без них dpkg на вопрос
    # «заменить изменённый конфиг?» в non-tty отвечает по умолчанию, и
    # обновление пакета молча оставляет старый conffile (или падает).
    APT_INSTALL_OPTS = (
        '-o', 'Dpkg::Options::=--force-confdef',
        '-o', 'Dpkg::Options::=--force-confold',
    )

    def install_update(self, package):
        # Установка обновления пакета через apt-get
        error_message = None
        installed_version = None
        
        _log(f"=== INSTALL_UPDATE START ===")
        _log(f"Package: {package}")
        
        try:
            _log(f"Running: apt-get install -y {package}")
            # Индексы могли устареть между проверкой и установкой: старые
            # версии из списка обновлений уже удалены из зеркала (404).
            self.refresh_apt_lists_if_stale()
            result = subprocess.run(
                [*apt_prefix(), 'apt-get', 'install', '-y', *self.APT_INSTALL_OPTS, package],
                capture_output=True,
                text=True,
                timeout=300,  # 5 минут на установку
                check=False,
                env=apt_env(DEBIAN_FRONTEND='noninteractive'),
            )
            
            _log(f"apt-get exit code: {result.returncode}")
            _log(f"apt-get stdout length: {len(result.stdout)} chars")
            _log(f"apt-get stderr length: {len(result.stderr)} chars")
            
            if result.stdout:
                _log(f"apt-get stdout (last 500 chars): {result.stdout[-500:]}")
            if result.stderr:
                _log(f"apt-get stderr (last 500 chars): {result.stderr[-500:]}")
            
            if result.returncode == 0:
                _log(f"apt-get install succeeded for {package}")
                # Получаем установленную версию пакета
                try:
                    _log(f"Checking installed version with: dpkg-query -W -f=${{Version}} {package}")
                    version_result = subprocess.run(
                        ['dpkg-query', '-W', '-f=${Version}', package],
                        capture_output=True,
                        text=True,
                        timeout=5
                    )
                    _log(f"dpkg-query exit code: {version_result.returncode}")
                    if version_result.returncode == 0:
                        installed_version = version_result.stdout.strip()
                        _log(f"Installed version from dpkg-query: {installed_version}")
                    else:
                        _log(f"dpkg-query failed: {version_result.stderr}")
                except Exception as e:
                    _log(f"Exception getting version: {e}")
                    import traceback
                    _log(f"Traceback: {traceback.format_exc()}")
                _log(f"=== INSTALL_UPDATE SUCCESS ===")
                return True, installed_version, None
            else:
                error_message = result.stderr[:500] if result.stderr else result.stdout[:500] or 'Unknown error'
                _log(f"apt-get install FAILED for {package}")
                _log(f"Error message: {error_message}")
                _log(f"=== INSTALL_UPDATE FAILED ===")
                return False, None, error_message
        except subprocess.TimeoutExpired:
            error_message = f"Timeout while installing {package} (exceeded 5 minutes)"
            _log(f"=== INSTALL_UPDATE TIMEOUT ===")
            _log(error_message)
            return False, None, error_message
        except Exception as e:
            error_message = f"Error installing {package}: {str(e)}"
            _log(f"=== INSTALL_UPDATE EXCEPTION ===")
            _log(error_message)
            import traceback
            _log(f"Traceback: {traceback.format_exc()}")
            return False, None, error_message

    def send_updates(self, updates, os_info=None, check_error=''):
        # Отправка списка обновлений на сервер
        if os_info is None:
            os_info = self.get_os_info()
        
        # Добавляем node_id к каждому обновлению (если доступен)
        # node_id будет заполнен на сервере на основе токена
        
        data = {
            'node_name': self.node_name,
            'os_info': os_info,
            'updates': updates
        }
        # Причина сбоя проверки. Пустой список при ошибке apt — это НЕ «нода
        # обновлена», и панель не должна стирать ранее собранный список.
        if check_error:
            data['check_error'] = str(check_error)[:500]
        
        _log(f"Sending {len(updates)} updates to server", level="debug")
        resp = _request_with_retry(
            "POST",
            f"{self.master_url}/api/updates.php?action=report",
            json=data,
            headers=self.headers,
            verify=_get_verify(),
            timeout=30
        )
        
        if resp and resp.status_code in (200, 201):
            _log("Updates sent successfully", level="debug")
            return True
        else:
            _log(f"Failed to send updates: status={resp.status_code if resp else 'no response'}", level="error")
            return False

    def report_update_result(self, package, success, version=None, message=None):
        # Отправка результата установки обновления на сервер
        if version is None:
            version = ''
        if message is None:
            message = 'Update installed successfully' if success else 'Update installation failed'
        
        data = {
            'package': package,
            'version': version,
            'success': success,
            'message': message,
            'node_name': self.node_name
        }
        
        _log(f"Reporting update result for {package}: success={success}, version={version}", level="debug")
        _log(f"Data to send: {data}", level="debug")
        _log(f"URL: {self.master_url}/api/updates.php?action=result", level="debug")
        
        try:
            resp = _request_with_retry(
                "POST",
                f"{self.master_url}/api/updates.php?action=result",
                json=data,
                headers=self.headers,
                verify=_get_verify(),
                timeout=30
            )
            
            if resp and resp.status_code in (200, 201):
                _log(f"Update result reported successfully: status={resp.status_code}", level="debug")
                return True
            else:
                _log(f"Failed to report update result: status={resp.status_code if resp else 'no response'}", level="error")
                if resp:
                    _log(f"Response text: {resp.text[:200]}", level="debug")
                return False
        except Exception as e:
            _log(f"Exception while reporting update result: {e}", level="error")
            import traceback
            _log(f"Traceback: {traceback.format_exc()}", level="error")
            return False

    def install_root(self) -> pathlib.Path:
        # /opt/monitoring/agent/main.py → /opt/monitoring
        return pathlib.Path(__file__).resolve().parent.parent

    @staticmethod
    def _commit_same(a: str, b: str) -> bool:
        a = (a or '').strip().lower()
        b = (b or '').strip().lower()
        if not a or not b:
            return False
        return a.startswith(b) or b.startswith(a)

    def _ensure_git_runtime_env(self) -> None:
        """Чтобы любой git (даже без -c) видел safe.directory=*."""
        # Выкидываем чужие GIT_CONFIG_* (напр. сломанный systemd drop-in,
        # где GIT_TERMINAL_PROMPT попал в ключ конфига) — иначе git падает
        # на разборе командной строки: "key does not contain a section".
        for key in [k for k in os.environ if k.startswith('GIT_CONFIG_')]:
            if key not in ('GIT_CONFIG_COUNT', 'GIT_CONFIG_KEY_0', 'GIT_CONFIG_VALUE_0'):
                os.environ.pop(key, None)
        os.environ['GIT_CONFIG_COUNT'] = '1'
        os.environ['GIT_CONFIG_KEY_0'] = 'safe.directory'
        os.environ['GIT_CONFIG_VALUE_0'] = '*'
        os.environ['GIT_TERMINAL_PROMPT'] = '0'

    def _git_cmd(self, root: pathlib.Path, *args: str, timeout: int = 120) -> subprocess.CompletedProcess:
        self._ensure_git_runtime_env()
        cmd = [
            'git',
            '-c', 'safe.directory=*',
            '-c', f'safe.directory={root}',
            '-C', str(root),
            *args,
        ]
        return subprocess.run(cmd, capture_output=True, text=True, timeout=timeout)

    def _ensure_git_safe_directory(self, root: pathlib.Path) -> None:
        """Пишем safe.directory в .git/config (без --system — часто Permission denied)."""
        self._ensure_git_runtime_env()
        root_s = str(root)
        git_dir = root / '.git'
        if not git_dir.exists():
            return
        try:
            self._git_cmd(root, 'config', '--local', '--unset-all', 'safe.directory', timeout=10)
        except Exception:
            pass
        try:
            self._git_cmd(root, 'config', '--local', '--add', 'safe.directory', '*', timeout=10)
            self._git_cmd(root, 'config', '--local', '--add', 'safe.directory', root_s, timeout=10)
        except Exception:
            pass

    @staticmethod
    def _git_error_human(raw: str, root: str) -> str:
        t = (raw or '').lower()
        if 'dubious ownership' in t or 'safe.directory' in t:
            return (
                f'Git блокирует каталог (safe.directory). На ноде один раз: '
                f"sudo git -c 'safe.directory=*' -C {root} fetch origin && "
                f"sudo git -c 'safe.directory=*' -C {root} reset --hard origin/main && "
                f'sudo systemctl restart monitoring-agent'
            )
        if 'permission denied' in t or 'cannot open' in t or 'index.lock' in t or 'unable to create' in t:
            return (
                f'Нет прав на запись в {root}/.git. Обновите от root: '
                f"sudo git -c 'safe.directory=*' -C {root} fetch origin && "
                f"sudo git -c 'safe.directory=*' -C {root} reset --hard origin/main && "
                f'sudo systemctl restart monitoring-agent'
            )
        if 'could not resolve' in t or 'unable to access' in t or 'failed to connect' in t or 'timed out' in t:
            return 'Нет доступа к origin (сеть/DNS/GitHub). Проверьте исходящий HTTPS с ноды.'
        if 'not a git' in t:
            return f'Установка не git-репозиторий: {root}'
        text = (raw or 'git error').strip()
        return text[:700]

    def _git_fetch_origin(self, root: pathlib.Path) -> subprocess.CompletedProcess:
        last = None
        for attempt in range(3):
            last = self._git_cmd(root, 'fetch', 'origin', '--prune', timeout=120)
            if last.returncode == 0:
                return last
            err = (last.stderr or last.stdout or '').lower()
            if 'permission' in err or 'insufficient' in err:
                if self._try_fix_git_permissions(root):
                    continue
                break
            if 'dubious' in err:
                break
            time.sleep(1.5 * (attempt + 1))
        return last

    def _try_fix_git_permissions(self, root: pathlib.Path) -> bool:
        """Попытка починить права на .git через sudo chown (без пароля)."""
        import getpass
        user = getpass.getuser()
        git_dir = str(root / '.git')
        try:
            proc = subprocess.run(
                ['sudo', '-n', 'chown', '-R', f'{user}:{user}', git_dir],
                capture_output=True, text=True, timeout=30,
            )
            if proc.returncode == 0:
                return True
        except Exception:
            pass
        return False

    def agent_version_info(self) -> dict:
        root = self.install_root()
        version = '0.0.0'
        ver_file = pathlib.Path(__file__).resolve().parent / 'VERSION'
        try:
            if ver_file.is_file():
                version = ver_file.read_text(encoding='utf-8').strip().splitlines()[0].strip() or version
        except Exception:
            pass
        commit = ''
        branch = ''
        dirty = False
        try:
            if (root / '.git').exists():
                probe = self._git_cmd(root, 'rev-parse', '--short', 'HEAD', timeout=10)
                if probe.returncode == 0:
                    commit = (probe.stdout or '').strip()
                br = self._git_cmd(root, 'rev-parse', '--abbrev-ref', 'HEAD', timeout=10)
                if br.returncode == 0:
                    branch = (br.stdout or '').strip()
                dirty = self._git_cmd(root, 'diff', '--quiet', timeout=10).returncode != 0
        except Exception as e:
            _log(f"agent version git probe failed: {e}")
        return {
            'agent_version': version,
            'agent_commit': commit,
            'agent_branch': branch or 'main',
            'agent_dirty': dirty,
            'install_root': str(root),
        }

    def check_agent_update(self) -> dict:
        root = self.install_root()
        self._ensure_git_safe_directory(root)
        info = self.agent_version_info()
        if not (root / '.git').is_dir():
            return {
                **info,
                'ok': False,
                'update_available': False,
                'error': f'Установка не через git ({root})',
            }
        try:
            fetch = self._git_fetch_origin(root)
            if fetch.returncode != 0:
                err = (fetch.stderr or fetch.stdout or 'git fetch failed').strip()
                return {
                    **info,
                    'ok': False,
                    'update_available': False,
                    'error': self._git_error_human(err, str(root)),
                }
            branch = info.get('agent_branch') or 'main'
            if branch in ('HEAD', '', None):
                branch = 'main'
            remote_ref = f'origin/{branch}'
            remote_probe = self._git_cmd(root, 'rev-parse', '--short', remote_ref, timeout=10)
            if remote_probe.returncode != 0:
                remote_probe = self._git_cmd(root, 'rev-parse', '--short', 'origin/main', timeout=10)
                remote_ref = 'origin/main'
            if remote_probe.returncode != 0:
                err = (remote_probe.stderr or 'origin/main not found').strip()
                return {
                    **info,
                    'ok': False,
                    'update_available': False,
                    'error': self._git_error_human(err, str(root)),
                }
            remote = (remote_probe.stdout or '').strip()
            local = info.get('agent_commit') or ''
            available = bool(remote and local and not self._commit_same(remote, local))
            return {
                **info,
                'ok': True,
                'update_available': available,
                'agent_remote_commit': remote,
                'remote_ref': remote_ref,
                'error': None,
            }
        except Exception as e:
            return {**info, 'ok': False, 'update_available': False, 'error': self._git_error_human(str(e), str(root))}

    def update_agent(self) -> dict:
        # Команда с панели: fetch + reset --hard к origin (node.conf в .gitignore).
        # Не блокируем из‑за локальных правок tracked-файлов — иначе TrueNAS/ручные правки вечно «ошибка».
        checked = self.check_agent_update()
        if not checked.get('ok'):
            return checked
        root = self.install_root()
        remote_ref = checked.get('remote_ref') or 'origin/main'
        before = checked.get('agent_commit') or ''
        if not checked.get('update_available'):
            return {
                **checked,
                'ok': True,
                'updated': False,
                'message': f'Уже на {remote_ref} ({before or "unknown"})',
            }
        try:
            was_dirty = bool(checked.get('agent_dirty'))
            # Коммит до обновления: если ниже что-то сломается, возвращаемся
            # на него. Раньше отката не было вовсе: после reset --hard старый
            # код уже недоступен, и битое обновление уводило юнит в
            # crash-loop при StartLimitBurst=5.
            rev = self._git_cmd(root, 'rev-parse', 'HEAD', timeout=10)
            previous_commit = (rev.stdout or '').strip() if rev.returncode == 0 else ''
            reset = self._git_cmd(root, 'reset', '--hard', remote_ref, timeout=180)
            if reset.returncode != 0:
                # fallback: pull --ff-only
                branch = remote_ref.split('/', 1)[-1]
                pull = self._git_cmd(root, 'pull', '--ff-only', 'origin', branch, timeout=180)
                if pull.returncode != 0:
                    err = (reset.stderr or pull.stderr or 'git reset/pull failed').strip()
                    return {
                        **checked,
                        'ok': False,
                        'updated': False,
                        'error': self._git_error_human(err, str(root)),
                    }
            req = root / 'agent' / 'requirements.txt'
            pip = root / '.venv' / 'bin' / 'pip'
            if not pip.is_file():
                pip = root / '.venv' / 'bin' / 'pip3'
            if pip.is_file() and req.is_file():
                # returncode проверялся: раньше он игнорировался, и упавший pip
                # молча проглатывался, а агент всё равно перезапускался.
                try:
                    pip_run = subprocess.run(
                        [str(pip), 'install', '-q', '-r', str(req)],
                        capture_output=True, text=True, timeout=300,
                    )
                except Exception as exc:
                    pip_run = None
                    pip_err = f'{type(exc).__name__}: {exc}'
                else:
                    pip_err = (pip_run.stderr or pip_run.stdout or '').strip()
                if pip_run is None or pip_run.returncode != 0:
                    detail = (pip_err or 'без вывода')[-1500:]
                    if previous_commit:
                        back = self._git_cmd(root, 'reset', '--hard', previous_commit, timeout=120)
                        _log(
                            f'rollback after failed pip: rc={getattr(pip_run, "returncode", "exc")} '
                            f'prev={previous_commit[:8]} back_rc={back.returncode}'
                        )
                        return {
                            **checked,
                            'ok': False,
                            'updated': False,
                            'rolled_back': back.returncode == 0,
                            'error': 'Не удалось обновить зависимости, выполнен откат: ' + detail,
                        }
                    return {
                        **checked,
                        'ok': False,
                        'updated': False,
                        'rolled_back': False,
                        'error': 'Не удалось обновить зависимости: ' + detail,
                    }
            after = self.agent_version_info()
            self._exit_after_command = True
            msg = f"Обновлено {before} → {after.get('agent_commit')}"
            if was_dirty:
                msg += ' (локальные правки tracked сброшены)'
            return {
                **after,
                'ok': True,
                'updated': True,
                'update_available': False,
                'agent_remote_commit': after.get('agent_commit'),
                'message': msg,
                'error': None,
            }
        except Exception as e:
            return {
                **checked,
                'ok': False,
                'updated': False,
                'error': self._git_error_human(str(e), str(root)),
            }

    def report_agent_update(self, payload: dict) -> None:
        try:
            _request_with_retry(
                'POST',
                f'{self.master_url}/api/agent_update.php',
                params={'action': 'report'},
                json=payload,
                headers=self.headers,
                verify=_get_verify(),
                timeout=15,
            )
        except Exception as e:
            _log(f'agent_update report failed: {e}')
