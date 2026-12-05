"""HTTP regression coverage. Run against an empty disposable Azenta database."""
import http.cookiejar
import json
import re
import time
import subprocess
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

    def upload(self, path, goal, filename, content, document="0"):
        page = self.request(path)
        csrf = re.search(r'name="csrf" value="([^"]+)"', page)[1]
        boundary = "Azenta" + uuid4().hex
        fields = dict(action="upload", csrf=csrf, objective=goal, document=document, title="Renewal brief")
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'
                 for k, v in fields.items()]
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="{filename}"\r\n'
                     f'Content-Type: text/plain\r\n\r\n{content}\r\n--{boundary}--\r\n')
        request = urllib.request.Request(BASE + path, "".join(parts).encode(), headers={
            "Content-Type": "multipart/form-data; boundary=" + boundary})
        with self.http.open(request, timeout=10) as response:
            assert response.status == 200
            return response.read().decode()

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
employee.post(path, "edit_task", expected=422, objective=goal, task=task,
              title="Unauthorized change", due="2027-03-08", priority="Urgent")
admin.post(path, "edit_task", objective=goal, task=task, title="Send renewal proposals",
           due="2027-03-08", priority="Urgent", instructions="Include renewal dates.")
assert "Include renewal dates." in employee.request(path)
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
admin.post("/?p=chat", "message", expected=422, nonce=nonce, recipient=0, body="Different conversation")
dm = employee.request("/?p=messages&id=" + str(leader))
assert dm.count("Private renewal details") == 1
assert "Private renewal details" not in employee.request("/?p=messages")
outside.request("/?p=messages&id=" + str(leader), expected=422)
events = json.loads(employee.request("/?p=native&user=" + str(member)))["events"]
assert any(row["kind"] == "New chat message" for row in events)
assert any(row["kind"] == "Task assigned" for row in events)
native_tasks = json.loads(employee.request("/?p=api&view=tasks"))
assert any(row["id"] == int(task) and row["owner"] == member for row in native_tasks["items"])
edited_task = next(row for row in native_tasks["items"] if row["id"] == int(task))
assert (edited_task["title"], edited_task["due"], edited_task["priority"]) == ("Send renewal proposals", "2027-03-08", "Urgent")
assert any(row["id"] == member for row in native_tasks["people"])
discussion = "/?p=task_discussion&id=" + task
discussion_api = "/?p=api&view=task_discussion&id=" + task
employee.post(discussion, "task_comment", task=task, body="Pricing is ready.")
assert "Pricing is ready." in admin.request(discussion)
comments = json.loads(admin.request(discussion_api))["comments"]
assert comments[-1]["body"] == "Pricing is ready." and comments[-1]["author_name"] == "Member"
outside.request(discussion_api, expected=422)
outside.post("/", "task_comment", expected=422, task=task, body="Cross-workspace write")
native_chat = json.loads(employee.request("/?p=api&view=chat"))
assert any(row["id"] == leader for row in native_chat["directory"])
direct_path = "/?p=api&view=chat&peer=" + str(leader)
first_message = json.loads(employee.request(direct_path))["messages"][0]
admin.post("/?p=chat", "message", nonce=uuid4().hex, recipient=member, body="Follow-up")
new_messages = json.loads(employee.request(direct_path + "&after=" + str(first_message["id"])))["messages"]
assert [row["body"] for row in new_messages] == ["Follow-up"]
previous = json.loads(employee.request(direct_path + "&before=" + str(new_messages[0]["id"])))["messages"]
assert [row["id"] for row in previous] == [first_message["id"]]
outside.request(direct_path, expected=422)

# A recipient who had an empty conversation must catch up from zero rather than get only the newest page.
csrf = native(admin)["csrf"]
for index in range(63):
    admin.request("/", dict(action="message", csrf=csrf, nonce=uuid4().hex, recipient=0, body=f"Workspace message {index}"))
delta_path = "/?p=api&view=chat&delta=1&after="
first_batch = json.loads(employee.request(delta_path + "0"))
assert first_batch["hasMore"] and len(first_batch["messages"]) == 60
assert first_batch["messages"][0]["body"] == "Workspace message 0"
assert "directory" not in first_batch
last_batch = json.loads(employee.request(delta_path + str(first_batch["messages"][-1]["id"])))
assert not last_batch["hasMore"]
assert [row["body"] for row in last_batch["messages"]] == [f"Workspace message {i}" for i in range(60, 63)]
outside.request(direct_path + "&delta=1&after=0", expected=422)
Browser().request(delta_path + "0", expected=401)

unread = json.loads(employee.request("/?p=api&view=inbox&unread=1"))
assert unread["unread"] > 0 and all(row["read_at"] is None for row in unread["items"])
feed_path = "/?p=native&user=" + str(member)
first_alerts = json.loads(employee.request(feed_path))
assert first_alerts["unread"] == unread["unread"] and len(first_alerts["events"]) == 50
remaining_alerts = json.loads(employee.request(feed_path + "&after=" + str(first_alerts["events"][-1]["id"])))
assert remaining_alerts["events"][-1]["id"] == first_alerts["latest"]
assert json.loads(outside.request(feed_path))["events"] == []
employee.post("/?p=activity", "read_all_alerts")
assert json.loads(employee.request("/?p=api&view=inbox&unread=1"))["items"] == []
native_inbox = json.loads(employee.request("/?p=api&view=inbox"))
assert all(row["read_at"] is not None for row in native_inbox["items"])
admin.post("/?p=meetings", "meeting", title="Renewal review", starts="2027-03-01T13:30",
           url="https://example.org/meeting")
assert "Renewal review" in employee.request("/?p=meetings")
assert "Renewal review" not in outside.request("/?p=meetings")
assert json.loads(employee.request(feed_path))["unread"] == 1
meeting = re.search(r'name="meeting" value="(\d+)"', employee.request("/?p=meetings"))[1]
outside.post("/", "conference_token", expected=422, meeting=meeting)
employee.post("/", "conference_token", expected=422, meeting=meeting)
employee.post("/?p=meetings", "rsvp", meeting=meeting, response="Going")
assert "Member · Going" in admin.request("/?p=meetings")
uploaded = employee.upload(path, goal, "brief.txt", "Version one")
version = re.search(r'p=file&amp;id=(\d+)', uploaded)[1]
document = re.search(r'name="document" value="([1-9]\d*)"', uploaded)[1]
assert employee.request("/?p=file&id=" + version) == "Version one"
outside.request("/?p=file&id=" + version, expected=422)
employee.post(path, "review", expected=422, objective=goal, version=version, review="Approved", feedback="No")
admin.post(path, "review", objective=goal, version=version, review="Changes requested", feedback="Include totals")
revised = employee.upload(path, goal, "revised.txt", "Version two", document)
assert "Include totals" in revised and "v2" in revised
assert "Team workload" in admin.request("/")
subprocess.run(["php", "bin/platform-admin.php", str(leader)], check=True)
org = re.search(r'name="org" value="(\d+)"', admin.request("/?p=platform"))[1]
admin.post("/?p=platform", "license", org=org, plan="Licensed", expires="2020-01-01", seats=15)
assert "read-only" in employee.request("/")
assert json.loads(employee.request(discussion_api))["readOnly"]
employee.post(discussion, "task_comment", expected=422, task=task, body="Expired")
employee.post("/?p=chat", "message", expected=422, nonce=uuid4().hex, recipient=0, body="expired")
admin.post("/?p=platform", "license", org=org, plan="Licensed", expires="2099-01-01", seats=15)
employee.request("/", dict(action="logout", csrf="wrong"), expected=422)
employee.post("/?p=account", "logout")
assert "Sign in" in employee.request("/")
employee.post("/?p=login", "login", email=email, password=password)
assert "Close six renewals" in employee.request("/")
print("Passed: registration, invitation, role scope, task ownership, progress, private chat, retry deduplication, notification feed, meetings, tenant isolation, CSRF and login.")

