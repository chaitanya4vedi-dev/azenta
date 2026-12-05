"""HTTP regression coverage. Run against an empty disposable Azenta database."""
import http.cookiejar
import json
import re
import time
import urllib.error
import urllib.parse
import urllib.request
from html import unescape
from uuid import uuid4

BASE = "http://127.0.0.1:8890"
suffix = uuid4().hex[:10]
password = "Azenta-test-only-" + suffix


class Browser:
    def __init__(self):
        self.http = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(self, path="/", fields=None, expected=200):
        body = urllib.parse.urlencode(fields).encode() if fields else None
        try:
            response = self.http.open(BASE + path, body, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        page = response.read().decode()
        assert response.status == expected, (response.status, expected, page[-900:])
        return page

    def post(self, path, action, expected=200, **fields):
        page = self.request(path)
        match = re.search(r'name="csrf" value="([^"]+)"', page)
        assert match, page[-500:]
        return self.request(path, dict(fields, csrf=match[1], action=action), expected)

    def register(self, name):
        return self.post("/?p=register", "register", name=name, workspace=name,
                         email=name + suffix + "@example.org", password=password)


admin, employee, outside = Browser(), Browser(), Browser()
for attempt in range(20):
    try:
        admin.request()
        break
    except urllib.error.URLError:
        time.sleep(.25)
assert "recovery code" in admin.register("Alpha")
assert "recovery code" in outside.register("Beta")
native = lambda browser: json.loads(browser.request("/?p=native"))
leader = native(admin)["user"]
email = "member" + suffix + "@example.org"
invite = admin.post("/?p=team", "invite", email=email, role="Employee", manager=leader)
token = re.search(r'token=([a-f0-9]{48})', unescape(invite))[1]
employee.post("/?p=join", "join", token=token, email=email, name="Member", password=password)
member = native(employee)["user"]
obj = admin.post("/", "objective", title="Close six renewals", owner=leader,
                 due="2027-03-10", target=6, unit="renewals")
goal = re.search(r'name="objective" value="(\d+)"', obj)[1]
path = "/?p=objective&id=" + goal
employee.request(path, expected=422)
admin.post(path, "task", objective=goal, owner=member, title="Send proposals", due="2027-03-06")
task_page = employee.request(path)
assert "Who can see this objective?" in task_page
task = re.search(r'name="task" value="(\d+)"', task_page)[1]
employee.post(path, "status", objective=goal, task=task, status="Done")
assert "Done" in admin.request(path)
employee.post(path, "update", expected=422, objective=goal, amount=6, note="unauthorized")
admin.post(path, "update", objective=goal, amount=4, note="Four renewed")
assert "Four renewed" in employee.request(path)
outside.request(path, expected=422)
employee.request("/?p=platform", expected=422)
nonce = uuid4().hex
for _ in range(2):
    admin.post("/?p=chat", "message", nonce=nonce, recipient=member, body="Private renewal details")
dm = employee.request("/?p=messages&id=" + str(leader))
assert dm.count("Private renewal details") == 1
assert "Private renewal details" not in employee.request("/?p=messages")
outside.request("/?p=messages&id=" + str(leader), expected=422)
events = json.loads(employee.request("/?p=native&user=" + str(member)))["events"]
assert any(row["kind"] == "New chat message" for row in events)
assert any(row["kind"] == "Task assigned" for row in events)
admin.post("/?p=meetings", "meeting", title="Renewal review", starts="2027-03-01T13:30",
           url="https://example.org/meeting", agenda="Review remaining renewals")
assert "Renewal review" in employee.request("/?p=meetings")
assert "Renewal review" not in outside.request("/?p=meetings")
employee.request("/", dict(action="logout", csrf="wrong"), expected=422)
employee.post("/?p=account", "logout")
assert "Sign in" in employee.request("/")
employee.post("/?p=login", "login", email=email, password=password)
assert "Close six renewals" in employee.request("/")
print("Passed: registration, invitation, role scope, task ownership, progress, private chat, retry deduplication, notification feed, meetings, tenant isolation, CSRF and login.")

