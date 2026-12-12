#!/usr/bin/env python3
"""Тесты проверки и установки обновлений пакетов на ноде (agent/updater.py).

Закрывает регрессии, из-за которых страница «Обновления» врала:

  - сбой ``apt-get update`` (мёртвый сторонний репозиторий, 404) обрывал
    проверку целиком: агент присылал пустой список, панель стирала уже
    собранный и показывала «0 пакетов», как будто всё обновлено;
  - «текущая версия» бралась из ``apt-cache show``, который отдаёт версию
    кандидата из репозитория, поэтому в UI стояло «8.2.35 → 8.2.35»;
  - приоритет security определялся отдельным ``apt-cache policy`` на каждый
    пакет — на сотне пакетов проверка выходила за таймаут панели;
  - установка шла без noninteractive/force-confold, и dpkg на вопросе о
    conffile молча оставлял старую конфигурацию.

Запуск:  python3 tests/test_updates_agent.py
Выход:   0 — все проверки прошли, 1 — есть падения.
"""

import pathlib
import sys
import types

REPO = pathlib.Path(__file__).resolve().parent.parent
sys.path.insert(0, str(REPO / "agent"))

PASSED = 0
FAILED = 0


def check(ok: bool, name: str, detail: str = "") -> None:
    global PASSED, FAILED
    if ok:
        PASSED += 1
        print(f"  ok   {name}")
    else:
        FAILED += 1
        print(f"  FAIL {name}" + (f" — {detail}" if detail else ""))


def eq(actual, expected, name: str) -> None:
    check(actual == expected, name, f"получено {actual!r}, ожидалось {expected!r}")


import updater as updater_mod  # noqa: E402


class Proc:
    """Заглушка subprocess.CompletedProcess."""

    def __init__(self, returncode=0, stdout="", stderr=""):
        self.returncode = returncode
        self.stdout = stdout
        self.stderr = stderr


def with_fake_run(fake, func):
    """Подменяет subprocess.run внутри updater и возвращает результат func()."""
    real = updater_mod.subprocess.run
    updater_mod.subprocess.run = fake
    try:
        return func()
    finally:
        updater_mod.subprocess.run = real


def base(argv):
    """argv без префикса sudo: тест гоняется и от root, и от обычного юзера.

    runtime.apt_prefix() под root не добавляет ничего, а под monitoring —
    ``sudo -n``. Проверять надо саму команду apt, а не префикс.
    """
    argv = list(argv or [])
    if argv and str(argv[0]).split('/')[-1] == 'sudo':
        return argv[2:]
    return argv


def make_agent():
    class Agent(updater_mod.UpdaterMixin):
        node_name = "test-node"

        def get_os_info(self):
            return {"os_name": "Debian", "os_version": "11"}

    return Agent()


APT_UPDATE_BROKEN = Proc(
    returncode=100,
    stdout="Hit:1 http://deb.debian.org bullseye InRelease\n"
           "Err:2 https://pkg.cloudflareclient.com bullseye Release\n"
           "  404  Not Found\n"
           "Reading package lists...\n",
    stderr="E: The repository 'https://pkg.cloudflareclient.com bullseye Release' "
           "no longer has a Release file.\n",
)

APT_LIST_TWO = Proc(
    returncode=0,
    stdout="Listing...\n"
           "curl/bookworm 7.74.0-1.3+deb11u7 amd64 [upgradable from: 7.74.0-1.3+deb11u5]\n"
           "openssl/oldstable-security 1.1.1w-0+deb11u1 amd64 [upgradable from: 1.1.1n-0+deb11u5]\n",
)

# Тот же формат, но на русской локали (Home Assistant): заголовок и маркер
# переведены, поэтому прежний парсер по подстроке 'upgradable' ничего не находил.
APT_LIST_RU = (
    "Вывод списка…\n"
    "armbian-firmware/bookworm,bookworm 26.11.6 all [может быть обновлён с: 26.11.0-trunk]\n"
    "curl/bookworm 7.74.0-1.3+deb11u7 amd64 [может быть обновлён с: 7.74.0-1.3+deb11u5]\n"
)

DPKG_W = Proc(returncode=0, stdout="curl\t7.74.0-1.3+deb11u5\nbash\t5.1-2\n")
POLICY = Proc(
    returncode=0,
    stdout="curl:\n"
           "  Installed: 7.74.0-1.3+deb11u5\n"
           "  Candidate: 7.74.0-1.3+deb11u7\n"
           "  Version table:\n"
           "     7.74.0-1.3+deb11u7 500\n"
           "        500 http://deb.debian.org/debian bullseye/main amd64 Packages\n"
           "openssl:\n"
           "  Installed: 1.1.1n-0+deb11u5\n"
           "  Candidate: 1.1.1w-0+deb11u1\n"
           "  Version table:\n"
           "     1.1.1w-0+deb11u1 500\n"
           "        500 http://security.debian.org/debian-security bullseye-security/main amd64 Packages\n",
)


def test_broken_repo_does_not_kill_check():
    calls = []

    def fake(argv, **kwargs):
        calls.append(argv)
        if base(argv)[:2] == ["apt-get", "update"]:
            return APT_UPDATE_BROKEN
        if base(argv)[:3] == ["apt", "list", "--upgradable"]:
            return APT_LIST_TWO
        if base(argv)[:2] == ["dpkg-query", "-W"]:
            return DPKG_W
        if base(argv)[:2] == ["apt-cache", "policy"]:
            return POLICY
        raise AssertionError(f"неожиданный вызов {argv}")

    agent = make_agent()
    updates = with_fake_run(fake, agent.check_updates)

    eq(len(updates), 2, "список обновлений собран, несмотря на сбой apt-get update")
    check(
        "причина сбоя сохранена в last_updates_error",
        "no longer has a Release file" in agent.last_updates_error,
        agent.last_updates_error,
    )
    eq([u["package"] for u in updates], ["curl", "openssl"], "пакеты разобраны")


def test_current_version_from_dpkg():
    def fake(argv, **kwargs):
        if base(argv)[:2] == ["apt-get", "update"]:
            return Proc(returncode=0)
        if base(argv)[:3] == ["apt", "list", "--upgradable"]:
            return APT_LIST_TWO
        if base(argv)[:2] == ["dpkg-query", "-W"]:
            return DPKG_W
        if base(argv)[:2] == ["apt-cache", "policy"]:
            return POLICY
        raise AssertionError(f"неожиданный вызов {argv}")

    updates = with_fake_run(fake, make_agent().check_updates)
    curl = next(u for u in updates if u["package"] == "curl")
    eq(curl["current_version"], "7.74.0-1.3+deb11u5", "текущая версия — установленная")
    eq(curl["new_version"], "7.74.0-1.3+deb11u7", "новая версия — кандидат")
    check("текущая и новая версии различаются", curl["current_version"] != curl["new_version"])


def test_security_priority():
    def fake(argv, **kwargs):
        if base(argv)[:2] == ["apt-get", "update"]:
            return Proc(returncode=0)
        if base(argv)[:3] == ["apt", "list", "--upgradable"]:
            return APT_LIST_TWO
        if base(argv)[:2] == ["dpkg-query", "-W"]:
            return DPKG_W
        if base(argv)[:2] == ["apt-cache", "policy"]:
            # один вызов на все пакеты
            eq(len(argv), 4, "apt-cache policy вызван один раз на весь список")
            return POLICY
        raise AssertionError(f"неожиданный вызов {argv}")

    updates = with_fake_run(fake, make_agent().check_updates)
    by_name = {u["package"]: u for u in updates}
    eq(by_name["openssl"]["priority"], "security", "security-пакет помечен")
    eq(by_name["curl"]["priority"], "normal", "обычный пакет — normal")


def test_no_updates_no_error():
    def fake(argv, **kwargs):
        if base(argv)[:2] == ["apt-get", "update"]:
            return Proc(returncode=0)
        if base(argv)[:3] == ["apt", "list", "--upgradable"]:
            return Proc(returncode=0, stdout="Listing...\n")
        raise AssertionError(f"неожиданный вызов {argv}")

    agent = make_agent()
    updates = with_fake_run(fake, agent.check_updates)
    eq(updates, [], "пустой список при успешной проверке")
    eq(agent.last_updates_error, "", "ошибки нет")


def test_send_updates_passes_check_error():
    payloads = []

    def fake_request(method, url, **kwargs):
        payloads.append(kwargs.get("json") or {})
        return types.SimpleNamespace(status_code=200, text="{}")

    real = updater_mod._request_with_retry
    updater_mod._request_with_retry = fake_request
    try:
        agent = make_agent()
        agent.headers = {}
        agent.master_url = "http://panel.invalid"
        agent.send_updates([], agent.get_os_info(), "E: repository broken")
        agent.send_updates([], agent.get_os_info(), "")
    finally:
        updater_mod._request_with_retry = real

    eq(payloads[0].get("check_error"), "E: repository broken", "причина сбоя уходит в отчёт")
    check("без ошибки поле не отправляется", "check_error" not in payloads[1], str(payloads[1]))


def test_install_uses_noninteractive_options():
    calls = []

    def fake(argv, **kwargs):
        calls.append((list(argv), kwargs))
        return Proc(returncode=0, stdout="")

    agent = make_agent()
    ok, version, err = with_fake_run(fake, lambda: agent.install_update("curl"))

    # install_update после apt-get зовёт ещё dpkg-query — берём именно apt-get.
    apt_calls = [(argv, kw) for argv, kw in calls if base(argv)[:2] == ["apt-get", "install"]]
    check(len(apt_calls) == 1, "apt-get install вызван один раз", str(calls))
    argv, kw = apt_calls[0] if apt_calls else ([], {})

    check(ok is True, "установка успешна", str(err))
    eq(kw.get("env", {}).get("DEBIAN_FRONTEND"), "noninteractive", "DEBIAN_FRONTEND=noninteractive")
    check("Dpkg::Options::=--force-confdef" in argv, "force-confdef передан", str(argv))
    check("Dpkg::Options::=--force-confold" in argv, "force-confold передан", str(argv))


def test_apt_calls_use_sudo_for_nonroot():
    """Агент под пользователем monitoring не может писать в лок apt.

    Регрессия: именно из-за этого на Home Assistant проверка обновлений всегда
    падала с «Отказано в доступе». Теперь apt зовётся через sudo -n (правило
    NOPASSWD кладёт установщик), а не напрямую.
    """
    calls = []
    real_prefix = updater_mod.apt_prefix
    updater_mod.apt_prefix = lambda: ['/usr/bin/sudo', '-n']

    def fake(argv, **kwargs):
        calls.append(list(argv))
        if base(argv)[:2] == ["apt-get", "update"]:
            return Proc(returncode=0)
        if base(argv)[:3] == ["apt", "list", "--upgradable"]:
            return Proc(returncode=0, stdout="Listing...\n")
        raise AssertionError(f"неожиданный вызов {argv}")

    try:
        updates = with_fake_run(fake, make_agent().check_updates)
    finally:
        updater_mod.apt_prefix = real_prefix

    eq(updates, [], "проверка проходит с sudo-префиксом")
    check(
        all(str(a[0]).endswith('sudo') for a in calls),
        "apt и apt-get вызваны через sudo",
        str(calls),
    )


def test_apt_prefix_root_has_no_sudo():
    """Под root префикса нет; под обычным юзером — sudo -n (если он есть)."""
    import os as os_mod
    real_euid = os_mod.geteuid
    try:
        os_mod.geteuid = lambda: 0
        eq(updater_mod.apt_prefix(), [], "root: без sudo")
        os_mod.geteuid = lambda: 1000
        if os_mod.path.exists('/usr/bin/sudo'):
            eq(updater_mod.apt_prefix(), ['/usr/bin/sudo', '-n'], "не root: sudo -n")
        else:
            eq(updater_mod.apt_prefix(), [], "sudo нет: без префикса")
    finally:
        os_mod.geteuid = real_euid


def test_parses_localized_apt_list():
    """На ноде с русской локалью `apt list` печатает свой маркер по-русски.

    Регрессия с Home Assistant: вывод был «[может быть обновлён с: …]», парсер
    требовал подстроку 'upgradable' и молча возвращал пустой список.
    """
    seen_env = {}

    def fake(argv, **kwargs):
        if base(argv)[:2] == ["apt-get", "update"]:
            return Proc(returncode=0)
        if base(argv)[:3] == ["apt", "list", "--upgradable"]:
            seen_env.update(kwargs.get("env") or {})
            return Proc(returncode=0, stdout=APT_LIST_RU)
        if base(argv)[:2] == ["dpkg-query", "-W"]:
            return Proc(returncode=0, stdout="curl\t7.74.0-1.3+deb11u5\n")
        if base(argv)[:2] == ["apt-cache", "policy"]:
            return Proc(returncode=0, stdout="")
        raise AssertionError(f"неожиданный вызов {argv}")

    updates = with_fake_run(fake, make_agent().check_updates)
    eq([u["package"] for u in updates], ["armbian-firmware", "curl"], "локализованный вывод разобран")
    eq(updates[1]["new_version"], "7.74.0-1.3+deb11u7", "версия из локализованной строки")
    eq(seen_env.get("LC_ALL"), "C", "apt вызван с LC_ALL=C")


def main() -> int:
    print("check_updates:")
    test_broken_repo_does_not_kill_check()
    test_current_version_from_dpkg()
    test_security_priority()
    test_no_updates_no_error()
    test_parses_localized_apt_list()
    print("sudo для non-root агента:")
    test_apt_calls_use_sudo_for_nonroot()
    test_apt_prefix_root_has_no_sudo()
    print("send_updates / install_update:")
    test_send_updates_passes_check_error()
    test_install_uses_noninteractive_options()
    print(f"\nитого: {PASSED} прошло, {FAILED} упало")
    return 0 if FAILED == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
