#!/usr/bin/env python3
"""Drives MyPhone on an emulator against a real Asterisk (see .github/workflows/android.yml)."""
import base64, html, os, re, subprocess, sys, time

APP = "com.rockshotel.myphone"
FAILED = []


def run(*cmd, timeout=60):
    try:
        return subprocess.run(cmd, capture_output=True, text=True, timeout=timeout, errors="replace").stdout
    except subprocess.TimeoutExpired:
        return ""


sh = lambda c, timeout=60: run("adb", "shell", c, timeout=timeout)
ast = lambda c: run("sudo", "asterisk", "-rx", c)


def parse(xml):
    out = []
    for n in re.findall(r"<node [^>]*>", xml):
        g = lambda k: html.unescape((re.search(rf' {k}="([^"]*)"', n) or [0, ""])[1])
        out.append((g("resource-id").split("/")[-1], g("text"), g("content-desc"), list(map(int, re.findall(r"\d+", g("bounds"))))))
    return out


fast = None


def in_call(yes):
    """`uiautomator dump` waits for the screen to stop changing, it never does during a call because of the timer.
    uiautomator2 doesn't. Both can't run at the same time."""
    global fast
    if yes and not fast:
        import uiautomator2
        fast = uiautomator2.connect()
        fast.settings["wait_timeout"] = 5
        t = time.time(); print(f"      {len(nodes())} items on screen, read in {time.time() - t:.1f} s")
    elif fast and not yes:
        fast.stop_uiautomator(); fast = None; time.sleep(2)


def nodes(windows=""):
    """Only the active window by default. Notifications displayed above it are in another one."""
    if fast:
        return parse(fast.dump_hierarchy())
    for _ in range(4):
        if "dumped to" in sh(f"uiautomator dump {windows} /data/local/tmp/u.xml 2>&1", 30):
            return parse(sh("cat /data/local/tmp/u.xml"))
        time.sleep(1)
    return []


def find(what, wait=15):
    """what: id, exact text or description. Several can be given, separated by |"""
    end = time.time() + wait
    while True:
        for windows in ("", "--windows"):
            for n in nodes(windows):
                if any(w in n[:3] for w in what.split("|")):
                    return n
        if time.time() > end:
            return None
        time.sleep(1)


def tap(what, wait=15):
    n = find(what, wait)
    if not n:
        raise AssertionError(f"[{what}] is not on screen: " + ", ".join(sorted({t for x in nodes() for t in x[:3] if t}))[:900])
    x1, y1, x2, y2 = n[3]
    sh(f"input tap {(x1 + x2) // 2} {(y1 + y2) // 2}")
    time.sleep(1)


def shot(name):
    data = subprocess.run(["adb", "exec-out", "screencap", "-p"], capture_output=True, timeout=60).stdout
    open(f"out/{name}.png", "wb").write(data)


def until(test, wait, what):
    end = time.time() + wait
    while not test():
        if time.time() > end:
            raise AssertionError(what() if callable(what) else what)
        time.sleep(1)


registered = lambda: "Contact:  201/" in ast("pjsip show aors")
channel = lambda: (re.search(r"^(PJSIP/201-\w+)!.*", ast("core show channels concise"), re.M) or [None, None])
state = lambda: (re.search(r"^PJSIP/201-\w+!(?:[^!]*!){3}([^!]*)", ast("core show channels concise"), re.M) or [0, ""])[1]
log = lambda text: text in open("/var/log/asterisk/full", errors="replace").read()


def rtp():
    m = re.search(r"201-\S+\s+\S+\s+\S+\s+(\d+)\S*\s+\d+\s+\d+\s+[\d.]+\s+(\d+)", ast("pjsip show channelstats"))
    return tuple(map(int, m.groups())) if m else (0, 0)


def audio():
    time.sleep(1); a = rtp(); time.sleep(3); b = rtp()
    if b == (0, 0): print(ast("pjsip show channelstats"))
    assert b[0] - a[0] > 60 and b[1] - a[1] > 60, f"no audio in both directions: {a} -> {b}"


def sdp():
    """Direction of the audio in each SIP message, when they are logged. Nothing means both, that's the default."""
    text = open("/var/log/asterisk/full", errors="replace").read()
    return [(re.findall(r"^a=(sendonly|recvonly|inactive|sendrecv)", m, re.M) or ["both"])[0]
            for m in re.split(r"<--- (?:Received|Transmitting) SIP", text)[1:] if "m=audio" in m]


def call_app():
    ast("channel originate Local/app@from-internal extension echo@from-internal")


def hang_up():
    ast("channel request hangup all")
    until(lambda: not channel()[0], 10, "call hasn't ended")
    time.sleep(2)


def rings(wait=20):
    t = time.time()
    until(lambda: state() == "Ringing", wait, "the app doesn't ring")
    print(f"      rings after {time.time() - t:.0f} s")


def slide(to):
    """Buttons are replaced by a slider when the screen is locked"""
    n = find("sliding_button|answer_call|hang_up|Cevapla|Yanıtla|Answer|Reddet|Decline", 20)
    if n and n[0] == "sliding_button":
        x, y = (n[3][0] + n[3][2]) // 2, (n[3][1] + n[3][3]) // 2
        sh(f"input swipe {x} {y} {1000 if to == 'answer' else 20} {y} 600")
        return True
    return False


def answered_from_screen():
    if not slide("answer"):
        tap("answer_call|Cevapla|Yanıtla|Answer", 20)
    until(lambda: state() == "Up", 10, "not answered")
    audio()


def ring_and_answer(name, caller=None):
    assert "isForeground=true" in sh(f"dumpsys activity services {APP}"), "service which keeps the app alive isn't running"
    call_app(); rings(); time.sleep(2); shot(name)
    if caller:
        shown = {t for n in nodes("--windows") for t in n[1:3]}
        assert caller in shown, f"name of the caller isn't displayed: {shown}"
    answered_from_screen(); hang_up()


def open_app():
    sh(f"am start -W -n $(cmd package resolve-activity --brief {APP} | tail -1)")
    time.sleep(2)


def write(field, text):
    tap(field)
    sh("input keyevent 123" + " 67" * 20)  # End, then delete what is there
    sh(f"input text {text}"); time.sleep(1)
    if "mInputShown=true" in sh("dumpsys input_method"):
        sh("input keyevent BACK"); time.sleep(1)


def typed(field):
    n = find(field, 3)
    return n[1] if n else None


def sign_in(password):
    write("username", "201"); write("password", password)
    tap("eye"); shown = typed("password"); tap("eye")  # Test data only, checks what has really been typed
    print(f"      typed [{typed('username')}] [{shown}]", flush=True)
    tap("login")


def step(name):
    def wrap(f):
        only = os.environ.get("ONLY")
        if only and not re.search(only, f.__name__):
            return f
        try:
            f(); print("PASS ", name, flush=True)
        except Exception as e:
            FAILED.append(name); print("FAIL ", name, "-", e, flush=True)
            shot("hata-" + f.__name__)
            ast("channel request hangup all"); shot("hata-" + f.__name__ + "-son"); sh("input keyevent HOME"); time.sleep(2)
        return f
    return wrap


os.makedirs("out", exist_ok=True)


@step("Wrong password is refused")
def wrong_password():
    open_app()
    for _ in range(3):
        if find("username", 12): break
        if find("grant_all_permissions", 2): tap("grant_all_permissions")
        n = find("Allow|Allow all|While using the app|İzin ver", 3)
        if n: tap("Allow|Allow all|While using the app|İzin ver")
    # The app forbids screenshots by default
    f = f"/data/data/{APP}/files/.linphonerc"
    sh(f"am force-stop {APP}"); sh(f"sed -e '/^enable_secure_mode=/d' -e 's/^\\[ui\\]$/[ui]\\nenable_secure_mode=0/' {f} > /data/local/tmp/rc; cat /data/local/tmp/rc > {f}")
    open_app(); assert find("username", 30), "login page isn't displayed"
    shot("01-giris")
    sign_in("wrong")
    time.sleep(6); shot("02-yanlis-sifre")
    assert not registered(), "registered with a wrong password"
    assert find("login", 5), "left the login page"


@step("Login, only with user name & password")
def login():
    sign_in("test-only")
    try:
        until(registered, 30, "not registered")
    except AssertionError:
        shot("02-dogru-sifre")
        for l in run("adb", "logcat", "-d", timeout=60).splitlines():
            if re.search(r"auth info|Authoriz|SIP/2.0 40|Newly created account|REGISTER sip", l): print("     ", l[33:220])
        raise
    time.sleep(4); shot("03-ana-ekran")
    n = find("Allow|İzin ver", 5)  # Battery optimisation
    if n: tap("Allow|İzin ver")


if FAILED and not registered():
    print("Not logged in, nothing else can be tested"); sys.exit(1)


@step("Company directory & Casino filter")
def directory():
    open_app()
    if find("contacts", 5): tap("contacts")
    assert find("Ayşe Yılmaz", 30), "directory isn't displayed"
    shot("04-rehber"); tap("Casino"); time.sleep(2)
    names = {n[1] for n in nodes()}
    shot("05-casino")
    assert "Mehmet Şahin" in names and "Ayşe Yılmaz" not in names, names


def dial():
    in_call(False); open_app()
    if not find("Mehmet Şahin", 5): tap("contacts")
    tap("Mehmet Şahin"); time.sleep(2); shot("06-kisi")
    if not channel()[0]: tap("call|Ara|call_label")  # Already calling when it was the list of calls
    until(lambda: state() == "Up", 15, "not connected"); in_call(True)


@step("Contact with a picture, cell phone & email")
def contact():
    open_app()
    if not find("Tümü", 5): tap("contacts")
    tap("Tümü"); time.sleep(3); shot("05-resim"); tap("Ayşe Yılmaz"); time.sleep(2); shot("05-kisi-resimli")
    names = {t for n in nodes() for t in n[:3] if t}
    assert {"Dahili", "210", "GSM", "+90 532 000 00 10", "ayse@example.com"} <= names, names
    assert "PHOTO OK" in open("directory.log").read(), "picture wasn't downloaded"
    sh("input keyevent BACK"); time.sleep(1); tap("Casino")


@step("Call from the directory with one tap")
def one_tap():
    in_call(False); open_app()
    if not find("Mehmet Şahin", 5): tap("contacts")
    row = find("Mehmet Şahin", 5)[3]; middle = (row[1] + row[3]) // 2
    b = [n[3] for n in nodes() if "call_contact" in n[:3] and n[3][1] <= middle <= n[3][3]]
    assert b, "no call button next to the name"
    sh(f"input tap {(b[0][0] + b[0][2]) // 2} {(b[0][1] + b[0][3]) // 2}")
    until(lambda: state() == "Up", 15, "not connected"); in_call(True)
    names = {t for n in nodes() for t in n[:3] if t}
    assert "301 · Casino · Kasa" in names, names
    assert not names & {"Mesajlar", "Arama şifreli değil"}, names
    hang_up(); in_call(False)


@step("Outgoing call, audio in both directions")
def outgoing():
    dial()
    time.sleep(2); shot("07-gorusme")
    audio()


@step("Digits during a call")
def digits():
    if state() != "Up": dial()
    try:
        tap("numpad", 4)
    except AssertionError:
        tap("call_actions_handle", 5); tap("numpad", 5)
    for d in "573": tap(f"digit_{d}", 6)
    shot("08-tuslar")
    received = lambda: "".join(re.findall(r"DTMF end '(.)' received on PJSIP/201", open("/var/log/asterisk/full", errors="replace").read()))
    until(lambda: received() == "573", 10, lambda: f"digits received by the PBX: [{received()}]")
    sh("input keyevent BACK"); time.sleep(1)


@step("Hold & resume")
def hold():
    if state() != "Up": dial()
    if not find("pause_call", 3): tap("call_actions_handle", 5)
    ast("pjsip set logger on"); before = sdp()
    tap("pause_call", 6); time.sleep(3); shot("09-bekletme")
    print("      SIP sent by the app & answers:", sdp()[len(before):])
    assert "sendonly" in sdp()[len(before):], "the PBX wasn't told that the call is on hold"
    held = len(sdp())
    if not find("pause_call", 3): tap("call_actions_handle", 5)
    tap("pause_call", 6); time.sleep(3); print("      resumed:", sdp()[held:]); ast("pjsip set logger off")
    assert sdp()[held:] and "sendonly" not in sdp()[held:], "not resumed"
    audio()


@step("Transfer")
def transfer():
    if state() != "Up": dial()
    if not find("transfer", 3): tap("call_actions_handle", 5)
    tap("transfer", 6); time.sleep(3); shot("10-aktarma")
    ast("pjsip set logger on"); start = len(open("/var/log/asterisk/full", errors="replace").read())
    for d in "302": tap(f"digit_{d}", 6)
    tap("transfer", 6); time.sleep(2); shot("11-aktarma-onay")
    print("      transfer screen:", ", ".join(t for n in nodes() for t in n[:3] if t)[:500])
    n = find("confirm|Aktar|Onayla|ok", 5)
    if n: tap("confirm|Aktar|Onayla|ok")
    try:
        until(lambda: log("TEST transferred"), 15, "not transferred by the PBX")
        until(lambda: not channel()[0], 10, "the app is still in the call")
    finally:
        ast("pjsip set logger off")
        text = open("/var/log/asterisk/full", errors="replace").read()
        for m in re.findall(r"^(?:REFER .*|Refer-To: .*|SIP/2.0 [2-6]\d\d .*)$", text[start:], re.M)[:12]: print("     ", m)


hang_up(); in_call(False)


@step("Incoming call, app is displayed")
def foreground():
    open_app()
    ring_and_answer("12-gelen-acik", "Ayşe Yılmaz")


@step("Incoming call, app is in background")
def background():
    sh("input keyevent HOME"); time.sleep(5); ring_and_answer("13-gelen-arkaplan")


@step("Incoming call is declined, then a missed call is notified")
def decline():
    sh("input keyevent HOME"); time.sleep(2)
    call_app(); rings(); 
    if not slide("decline"): tap("hang_up|Reddet|Kapat|Decline", 15)
    until(lambda: not channel()[0], 10, "not declined")
    call_app(); rings(); hang_up()
    until(lambda: "Cevapsız" in sh("dumpsys notification --noredact"), 10, "no missed call notification")


@step("Incoming call, app removed from recent apps")
def swiped():
    sh("input keyevent HOME"); time.sleep(1)
    for t in re.findall(rf"taskId=(\d+): {APP}", sh("am stack list")): sh(f"am stack remove {t}")
    time.sleep(8); ring_and_answer("14-gelen-kapatilmis")


@step("Incoming call after 10 minutes, screen off & phone asleep (Doze)")
def doze():
    sh("input keyevent HOME"); sh("dumpsys battery unplug"); sh("input keyevent SLEEP"); time.sleep(3)
    print("      doze:", sh("dumpsys deviceidle force-idle").strip())
    time.sleep(600)
    print("      doze:", sh("dumpsys deviceidle get deep").strip())
    assert registered(), "not registered any more"
    call_app(); rings(); time.sleep(3); shot("15-gelen-uyku")
    assert "mWakefulness=Awake" in sh("dumpsys power"), "screen is still off"
    answered_from_screen(); hang_up()
    sh("dumpsys deviceidle unforce"); sh("dumpsys battery reset"); sh("input keyevent WAKEUP"); sh("wm dismiss-keyguard")


@step("Incoming call after the system has killed the app")
def killed():
    sh("input keyevent HOME"); time.sleep(1)
    pid = sh(f"pidof {APP}").strip(); assert pid, "not running"
    sh(f"su 0 kill -9 {pid}")
    until(lambda: sh(f"pidof {APP}").strip() not in ("", pid), 90, "not started again by Android")
    time.sleep(10); ring_and_answer("16-gelen-oldurulmus")


@step("Incoming call after switching from Wi-Fi to mobile data & back")
def network():
    sh("svc wifi disable"); time.sleep(20); ring_and_answer("17-gelen-mobil")
    sh("svc wifi enable"); time.sleep(20); ring_and_answer("18-gelen-wifi")


@step("Incoming call after airplane mode")
def airplane():
    sh("cmd connectivity airplane-mode enable"); time.sleep(20); sh("cmd connectivity airplane-mode disable"); time.sleep(30)
    ring_and_answer("19-gelen-ucak-modu")


@step("Incoming call after the phone was restarted, app not opened")
def reboot():
    run("adb", "reboot"); time.sleep(15); run("adb", "wait-for-device", timeout=240)
    until(lambda: sh("getprop sys.boot_completed").strip() == "1", 240, "phone hasn't started")
    sh("input keyevent WAKEUP"); sh("wm dismiss-keyguard")
    until(lambda: sh(f"pidof {APP}").strip(), 120, "app wasn't started")
    time.sleep(30); ring_and_answer("20-gelen-yeniden-baslatma")


crash = [x for x in run("adb", "logcat", "-d", "-b", "crash", timeout=60).splitlines() if APP in x]
print("Crashes:", crash or "none")
print(f"{len(FAILED)} failed:", FAILED)
sys.exit(1 if FAILED else 0)
