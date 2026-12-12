"""HTTP regression coverage. Run against an empty disposable Azenta database."""
import http.cookiejar
import io
import zipfile
import json
import re
import time
import subprocess
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timedelta, timezone
from html import unescape
from pathlib import Path
from uuid import uuid4

BASE = "http://127.0.0.1:8890"
suffix = uuid4().hex[:10]
password = "Azenta-test-only-" + suffix


class Browser:
    def __init__(self):
        self.http = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def request(self, path="/", fields=None, expected=200, headers=None):
        body = urllib.parse.urlencode(fields, doseq=True).encode() if fields else None
        request = urllib.request.Request(BASE + path, body, headers=headers or {})
        try:
            response = self.http.open(request, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        page = response.read().decode()
        assert response.status == expected, (response.status, expected, page[-900:])
        return page

    def post(self, path, action, expected=200, **fields):
        page = self.request(path)
        match = re.search(r'name="csrf" value="([^"]+)"', page)
        if action in ('register', 'join'):
            fields.setdefault('privacy_version', re.search(r'name="privacy_version" value="([^"]+)"', page)[1])
            fields.setdefault('privacy_ack', '1')
        for name in ('assignment_revision','commitment_revision','previous_balance','offer_revision','catalog_revision','share_revision'):
            version = re.search(r'name="'+name+r'" value="([^"]*)"', page)
            if version:
                fields.setdefault(name, version[1])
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

    def accounting_upload(self, source, kind, filename, content, company=0, direction="auto"):
        path = "/?p=imports&company=" + str(company)
        csrf = re.search(r'name="csrf" value="([^"]+)"', self.request(path))[1]
        boundary = "Azenta" + uuid4().hex
        fields = dict(action="business_import", csrf=csrf, source=source, kind=kind, currency="INR", sheet=1, company_id=company, bill_direction=direction)
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode()
                 for key, value in fields.items()]
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="import"; filename="{filename}"\r\n'
                     'Content-Type: application/octet-stream\r\n\r\n'.encode() + content + b"\r\n")
        request = urllib.request.Request(BASE + path, b"".join(parts) + f"--{boundary}--\r\n".encode(), headers={
            "Content-Type": "multipart/form-data; boundary=" + boundary})
        with self.http.open(request, timeout=10) as response:
            return response.read().decode()

    def attach_file(self, path, action, field, filename, content, expected=200, **extra):
        csrf = re.search(r'name="csrf" value="([^"]+)"', self.request(path))[1]
        boundary = "Azenta" + uuid4().hex
        fields = dict(action=action, csrf=csrf, **extra)
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode()
                 for key, value in fields.items()]
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{field}"; filename="{filename}"\r\n'
                     'Content-Type: application/octet-stream\r\n\r\n'.encode() + content + b"\r\n")
        request = urllib.request.Request(BASE + path, b"".join(parts) + f"--{boundary}--\r\n".encode(), headers={
            "Content-Type": "multipart/form-data; boundary=" + boundary})
        try:
            response = self.http.open(request, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            page = response.read().decode()
            assert response.status == expected, page[-900:]
            return page

    def commit_accounting(self, preview, kind, company=0):
        token = re.search(r'name="preview" value="([^"]+)"', preview)[1]
        fields = dict(kind=kind, preview=token, company_id=company)
        for index, group in re.findall(r'<select name="mapping\[(\d+)\]">(.*?)</select>', preview):
            fields[f'mapping[{index}]'] = re.search(r'<option value="([^"]*)" selected>', group)[1]
        return self.post("/?p=imports&company=" + str(company), "business_import_commit", **fields)

    def register(self, name):
        return self.post("/?p=register", "register", name=name, workspace=name + suffix,
                         email=name + suffix + "@example.org", password=password)


admin, employee, outside = Browser(), Browser(), Browser()
for attempt in range(20):
    try:
        admin.request()
        break
    except urllib.error.URLError:
        time.sleep(.25)
admin.post("/?p=register", "register", expected=422, name="No acknowledgement", workspace="No acknowledgement",
           email="noack" + suffix + "@example.org", password=password, privacy_ack="")
assert "recovery code" in admin.post("/?p=register", "register", name="Alpha", workspace="Alpha" + suffix,
                                      email="chaitanya4vedi.dev@gmail.com", password=password)
assert "recovery code" in outside.register("Beta")
native = lambda browser: json.loads(browser.request("/?p=native"))
leader = native(admin)["user"]
email = "member" + suffix + "@example.org"
invite = admin.post("/?p=team", "invite", email=email, role="Employee", manager=leader)
token = re.search(r'token=([a-f0-9]{48})', unescape(invite))[1]
employee.post("/?p=join", "join", token=token, email=email, name="Member", password=password)
member = native(employee)["user"]
def category_alerts(browser, category):
    return json.loads(browser.request("/?p=api&view=inbox&category=" + category))["items"]
assert [entry["detail"] for entry in category_alerts(admin, "team")] == ["Member joined your workspace."]
assert category_alerts(outside, "team") == []
Browser().post("/?p=join", "join", expected=422, token=token, email=email, name="Member", password=password)
assert len(category_alerts(admin, "team")) == 1
assert json.loads(admin.request("/?p=api&view=team"))["user"]["roleLabel"] == "Workspace owner"
assert not json.loads(admin.request("/?p=api&view=team"))["user"]["platform"]
employee.post("/", "invite", expected=422, email="invalid" + suffix + "@example.org", role="Admin", manager=leader)
workspace_admin, team_lead = Browser(), Browser()
for browser, label, role in ((workspace_admin, "WorkspaceAdmin", "Admin"), (team_lead, "TeamLead", "Team lead")):
    invited_email = label.lower() + suffix + "@example.org"
    invite = admin.post("/?p=team", "invite", email=invited_email, role=role, manager=leader)
    token = re.search(r'token=([a-f0-9]{48})', unescape(invite))[1]
    browser.post("/?p=join", "join", token=token, email=invited_email, name=label, password=password)
    assert json.loads(browser.request("/?p=api&view=team"))["user"]["roleLabel"] == role
workspace_admin.post("/?p=team", "invite", expected=422, email="secondadmin" + suffix + "@example.org", role="Admin", manager=leader)
workspace_admin.post("/?p=team", "member", expected=422, person=leader, role="Employee", manager=member, enabled=1)
team_lead.post("/", "invite", expected=422, email="unauthorized" + suffix + "@example.org", role="Employee", manager=leader)
obj = admin.post("/", "objective", title="Close six renewals", owner=leader,
                 due="2027-03-10", target=6, unit="renewals")
goal = re.search(r'name="objective" value="(\d+)"', obj)[1]
path = "/?p=objective&id=" + goal
employee.request(path, expected=422)
assert not json.loads(employee.request("/?p=business_lookup&scope=all&q=Close+six+renewals"))["items"]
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
assert sum(row["kind"] == "New chat message" and row["category"] == "chat"
           and row["detail"] == "Alpha · Direct message" and row["destination"] == "/?p=chat&id=" + str(leader)
           and row["device_enabled"] == 1 for row in events) == 1
private_search = "/?p=business_lookup&scope=all&q=Private+renewal+details"
assert any(row["type"] == "Direct message" and row["path"] == "/?p=chat&id=" + str(leader)
           for row in json.loads(employee.request(private_search))["items"])
assert not json.loads(outside.request(private_search))["items"]
work_search = json.loads(employee.request("/?p=business_lookup&scope=all&q=renewal"))["items"]
assert any(row["type"] == "Task" and row["path"] == "/?p=task_discussion&id=" + task for row in work_search)
assert any(row["type"] == "Objective" and row["path"] == path for row in work_search)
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
chat_url = "/?p=api&view=chat&size=10&page="
chat_one = json.loads(employee.request(chat_url + "1"))
chat_two = json.loads(employee.request(chat_url + "2"))
assert chat_one["pagination"]["total"] == 63 and chat_one["pagination"]["pages"] == 7
assert [row["body"] for row in chat_one["messages"]] == [f"Workspace message {i}" for i in range(53, 63)]
assert [row["body"] for row in chat_two["messages"]] == [f"Workspace message {i}" for i in range(43, 53)]
chat_web = employee.request("/?p=chat&page=2&size=10")
assert "Page 2 of 7" in chat_web and 'rel="prev"' in chat_web and 'rel="next"' in chat_web
assert 'data-history="1"' in chat_web and "Workspace message 43" in chat_web and "Workspace message 62" not in chat_web
outside.request(direct_path + "&delta=1&after=0", expected=422)
Browser().request(delta_path + "0", expected=401)

unread = json.loads(employee.request("/?p=api&view=inbox&unread=1"))
assert unread["unread"] > 0 and all(row["read_at"] is None for row in unread["items"])
feed_path = "/?p=native&user=" + str(member)
first_alerts = json.loads(employee.request(feed_path))
assert first_alerts["unread"] == unread["unread"] and len(first_alerts["events"]) == 50
remaining_alerts = json.loads(employee.request(feed_path + "&after=" + str(first_alerts["events"][-1]["id"])))
assert remaining_alerts["events"][-1]["id"] == first_alerts["latest"]
chat_alerts = first_alerts["events"] + remaining_alerts["events"]
assert sum(row["category"] == "chat" and row["detail"] == "Alpha · Workspace chat"
           and row["destination"] == "/?p=chat" and row["device_enabled"] == 1 for row in chat_alerts) == 63
workspace_search = "/?p=business_lookup&scope=all&q=Workspace+message+62"
assert any(row["type"] == "Workspace chat" for row in json.loads(employee.request(workspace_search))["items"])
assert not json.loads(outside.request(workspace_search))["items"]
assert json.loads(outside.request(feed_path))["events"] == []
employee.post("/?p=activity", "read_all_alerts")
assert json.loads(employee.request("/?p=api&view=inbox&unread=1"))["items"] == []
native_inbox = json.loads(employee.request("/?p=api&view=inbox"))
assert all(row["read_at"] is not None for row in native_inbox["items"])
admin.post("/?p=meetings", "meeting", title="Renewal review", starts="2027-03-01T13:30",
           duration="45", url="https://example.org/meeting")
assert "Renewal review" in employee.request("/?p=meetings")
assert "Renewal review" not in outside.request("/?p=meetings")
assert json.loads(employee.request(feed_path))["unread"] == 1
meeting = re.search(r'name="meeting" value="(\d+)"', employee.request("/?p=meetings"))[1]
calendar_path = "/?p=meeting_calendar&id=" + meeting
calendar = employee.request(calendar_path).replace("\r\n ", "")
assert "DTSTART:20270301T133000Z" in calendar and "DTEND:20270301T141500Z" in calendar
outside.request(calendar_path, expected=404)
event = next(row for row in json.loads(employee.request("/?p=api&view=inbox&unread=1"))["items"]
             if row["category"] == "meetings")
assert event["destination"] == "/?p=meetings&id=" + meeting + "#meeting-" + meeting
assert "Renewal review" in event["detail"] and event["detail"].endswith(" IST")
meeting_results = json.loads(employee.request("/?p=business_lookup&scope=all&q=Renewal+review"))["items"]
meeting_path = next(row["path"] for row in meeting_results if row["type"] == "Meeting")
assert 'id="meeting-' + meeting + '"' in employee.request(meeting_path.split("#")[0])
focused_meeting = json.loads(employee.request("/?p=api&view=meetings&id=" + meeting))["items"][0]
assert focused_meeting["id"] == int(meeting) and focused_meeting["duration_minutes"] == 45
outside.post("/", "conference_token", expected=422, meeting=meeting)
employee.post("/", "conference_token", expected=422, meeting=meeting)
employee.post("/?p=meetings", "rsvp", meeting=meeting, response="Going")
assert "Member · Going" in admin.request("/?p=meetings")
employee.post("/?p=meetings", "meeting_reschedule", expected=422, meeting=meeting, revision=1,
              title="Renewal review", starts="2027-03-02T10:06", timezone="Asia/Kolkata", duration=30)
admin.post("/?p=meetings", "meeting_reschedule", meeting=meeting, revision=1,
           title="Renewal review", starts="2027-03-02T10:06", timezone="Asia/Kolkata", duration=30)
rescheduled = json.loads(employee.request("/?p=api&view=meetings&id=" + meeting))["items"][0]
assert rescheduled["starts"] == "2027-03-02 04:36:00" and rescheduled["revision"] == 2 and not rescheduled["canManage"]
assert "SEQUENCE:1" in employee.request(calendar_path)
admin.post("/?p=meetings", "minutes", meeting=meeting, minutes_revision=rescheduled['minutesRevision'], minutes="Agree the renewal shortlist.")
admin.post("/?p=meetings", "minutes", expected=422, meeting=meeting, minutes_revision=rescheduled['minutesRevision'], minutes="Stale notes")
assert "Agree the renewal shortlist." in employee.request("/?p=meetings")
admin.post("/?p=meetings", "meeting_cancel", expected=422, meeting=meeting, revision=1)
admin.post("/?p=meetings", "meeting_cancel", meeting=meeting, revision=2)
assert json.loads(employee.request("/?p=api&view=meetings&id=" + meeting))["items"][0]["cancelled"]
employee.request(calendar_path, expected=404)
employee.post("/", "rsvp", expected=422, meeting=meeting, response="Tentative")
uploaded = employee.upload(path, goal, "brief.txt", "Version one")
assert any(row["type"] == "Document" for row in json.loads(employee.request("/?p=business_lookup&scope=all&q=Renewal+brief"))["items"])
version = re.search(r'p=file&amp;id=(\d+)', uploaded)[1]
document = re.search(r'name="document" value="([1-9]\d*)"', uploaded)[1]
assert employee.request("/?p=file&id=" + version) == "Version one"
outside.request("/?p=file&id=" + version, expected=422)
employee.post(path, "review", expected=422, objective=goal, version=version, review="Approved", feedback="No")
admin.post(path, "review", objective=goal, version=version, review="Changes requested", feedback="Include totals")
revised = employee.upload(path, goal, "revised.txt", "Version two", document)
assert "Include totals" in revised and "v2" in revised
assert "Team workload" in admin.request("/")
assert subprocess.run(["php", "bin/platform-admin.php", str(member)], capture_output=True).returncode != 0
subprocess.run(["php", "bin/platform-admin.php", str(leader)], check=True)
assert json.loads(admin.request("/?p=api&view=account"))["user"]["platform"]
workspace_admin.request("/?p=platform", expected=422)
org = re.search(r'<h2>Alpha' + suffix + r'</h2>.*?name="org" value="(\d+)"', admin.request("/?p=platform"))[1]
admin.post("/?p=platform", "license", org=org, plan="Licensed", expires="2020-01-01", seats=15)
assert "read-only" in employee.request("/")
assert json.loads(employee.request(discussion_api))["readOnly"]
employee.post(discussion, "task_comment", expected=422, task=task, body="Expired")
employee.post("/?p=chat", "message", expected=422, nonce=uuid4().hex, recipient=0, body="expired")
checkpoint = (datetime.now(timezone(timedelta(hours=5, minutes=30))).date() + timedelta(days=7)).isoformat()
admin.post("/?p=platform", "license", org=org, plan="Licensed", expires=checkpoint, seats=15)
assert json.loads(admin.request("/?p=api&view=account"))["license"]["daysRemaining"] == 7
subprocess.run(["php", "bin/workspace-jobs.php"], check=True)
subprocess.run(["php", "bin/workspace-jobs.php"], check=True)
license_alerts = lambda browser: json.loads(browser.request("/?p=api&view=inbox&category=licenses"))["items"]
owner_reminders = [notice for notice in license_alerts(admin) if "Alpha" + suffix in notice["detail"]]
assert len(owner_reminders) == 1 and "7 days remaining" in owner_reminders[0]["detail"]
assert owner_reminders[0]["destination"] == f"/?p=platform&id={org}#license-{org}"
assert any(notice["destination"] == "/?p=account" for notice in license_alerts(workspace_admin))
assert not license_alerts(employee)
admin.post("/?p=platform", "license", org=org, plan="Licensed", expires="2099-01-01", seats=15)
employee.request("/", dict(action="logout", csrf="wrong"), expected=422)
employee.post("/?p=account", "logout")
assert "Sign in" in employee.request("/")
employee.post("/?p=login", "login", email=email, password=password)
assert "Close six renewals" in employee.request("/")
print("Passed: registration, invitation, role scope, task ownership, progress, private chat, retry deduplication, notification feed, meetings, tenant isolation, CSRF and login.")



assert "Privacy notice" in Browser().request("/?p=privacy")
admin.request("/?p=operations")
assert "Current notice acknowledged." in employee.request("/?p=privacy")
case = employee.post("/?p=privacy_cases", "privacy_open", category="Access or export",
                     subject="Data access request " + suffix, body="Please provide my information.")
case_id = re.search(r'Private case #(\d+)', case)[1]
case_path = "/?p=privacy_case&id=" + case_id
outside.request(case_path, expected=422)
admin.post(case_path, "privacy_reply", status="Resolved", body="Request completed.", case=case_id)
assert "Request completed." in employee.request(case_path)
assert "Data access request" in admin.request("/?p=privacy_queue")

csv = """kind,external_id,name,phone,email,details,party_id,party_kind,currency,amount,balance,due
customer,C-1,Orbit Industries,+919000000123,billing@example.org,Ahmedabad,,,,,,
vendor,V-1,North Vendor,+919000000124,sales@example.org,,,,,,,
vendor,V-2,South Vendor,+919000000125,sales@example.org,,,,,,,
product,P-1,Lenovo Workstation,,,32 GB and 1 TB,,,,,,
bill,INV-44,Invoice INV-44,,,,C-1,customer,INR,40000,32000,2026-11-01
"""
preview = admin.accounting_upload("tally", "combined", "accounting.csv", csv.encode())
assert "Review import" in preview and "Orbit Industries" in preview
assert "Invoice INV-44" not in admin.request("/?p=bills")
assert "5 source records processed" in admin.commit_accounting(preview, "combined")
bills = admin.request("/?p=bills")
bill = re.search(r'p=bill&amp;id=(\d+)">Invoice INV-44', bills)[1]
bill_path = "/?p=bill&id=" + bill
assert "32,000.00" in bills and "Overdue" in bills
assert any(item["type"] == "Product" and item["title"] == "Lenovo Workstation"
           for item in json.loads(admin.request("/?p=business_lookup&q=workstation+lenovo"))["items"])
search_page = admin.request("/?p=business_search&company=0&q=workstation+lenovo", headers={"User-Agent": "AzentaBusiness/1"})
assert 'role="search"' in search_page and 'value="0" selected' in search_page
assert re.search(r'href="/\?p=catalog_item&amp;id=\d+"><div><strong>Lenovo Workstation</strong>', search_page)
assert not json.loads(outside.request("/?p=business_lookup&q=Lenovo"))["items"]
assert not json.loads(employee.request("/?p=business_lookup&q=INV-44"))["items"]
employee.request("/?p=business_lookup&mode=picker&kinds=vendor&q=North", expected=422)
employee.request(bill_path, expected=422)
outside.request(bill_path, expected=422)
assert "Invoice INV-44" in team_lead.request("/?p=bills&assignment=unassigned")
assert "Invoice INV-44" not in employee.request("/?p=bills&assignment=unassigned")
team_lead.post(bill_path, "business_assign", kind="bill", job=bill, **{"assignees[]": member})
assert not re.search(r'p=bill&amp;id=\d+">Invoice INV-44', team_lead.request("/?p=bills&assignment=unassigned"))
assert re.search(r'p=bill&amp;id=\d+">Invoice INV-44', team_lead.request("/?p=bills&assignment=" + str(member)))
assert "My business work" in employee.request("/?p=business")
assigned_bill = employee.request(bill_path)
assert 'data-contact-tap="call"' in assigned_bill
assert "https://wa.me/919000000123?text=" in assigned_bill and "mailto:billing@example.org?subject=" in assigned_bill
assert "the outstanding balance for Invoice INV-44 is INR 32,000.00" in urllib.parse.unquote(assigned_bill)
contact_attempt = dict(kind="bill", job=bill, channel="call", vendor="0", request_id=uuid4().hex)
employee.post(bill_path, "business_contact_tap", expected=204, **contact_attempt)
employee.post(bill_path, "business_contact_tap", expected=204, **contact_attempt)
employee.post(bill_path, "business_contact_tap", expected=204, **dict(contact_attempt, channel="whatsapp", request_id=uuid4().hex))
employee.post(bill_path, "business_contact_log", **dict(contact_attempt, request_id=uuid4().hex), outcome="No answer", details="Try again tomorrow.")
contact_history = admin.request(bill_path)
assert '<strong>1</strong><span>Call taps</span>' in contact_history
assert '<strong>1</strong><span>WhatsApp taps</span>' in contact_history
assert 'Call · No answer' in contact_history and 'Try again tomorrow.' in contact_history
outside.request(bill_path, dict(contact_attempt, csrf=re.search(r'name="csrf" value="([^\"]+)"', outside.request())[1], action="business_contact_tap"), expected=422)
employee.post(bill_path, "business_followup", kind="bill", job=bill, method="Phone", outcome="Payment promised",
              promised="2026-12-11T14:30", timezone="Asia/Kolkata", details="Spoke with the finance lead.")
assert "2026-12-11 14:30 IST" in admin.request(bill_path)
employee.post(bill_path, "business_followup", expected=422, kind="bill", job=bill, method="Phone",
              outcome="Payment promised", promised="2026-12-14T12:00", timezone="Asia/Kolkata", commitment_revision="stale")
assert "2026-12-11 14:30 IST" in admin.request(bill_path)
admin_inbox = json.loads(admin.request("/?p=api&view=inbox&category=collections"))
assert any(item["kind"] == "Payment promised" for item in admin_inbox["items"])
employee.post("/?p=notifications", "notification_settings", **{"categories[]": "chat"})
employee_alerts = json.loads(employee.request(feed_path + "&after=" + str(first_alerts["latest"])))["events"]
assert any(item["kind"] == "Payment promised" and item["device_enabled"] == 0 for item in employee_alerts)

preview = admin.accounting_upload("tally", "combined", "accounting.csv", csv.replace("40000,32000", "40000,20000").encode())
admin.commit_accounting(preview, "combined")
refreshed = admin.request(bill_path)
assert "20,000.00" in refreshed and "Spoke with the finance lead." in refreshed
assert json.loads(admin.request("/?p=business_revision&kind=bills"))["revision"] > 0
outside.request("/?p=business_revision&kind=bill&id=" + bill, expected=422)
assert len(re.findall(r'p=bill&amp;id=\d+">Invoice INV-44', admin.request("/?p=bills"))) == 1
subprocess.run(["php", "bin/workspace-jobs.php"], check=True)
subprocess.run(["php", "bin/workspace-jobs.php"], check=True)
assert admin.request(bill_path).split('data-refresh-section="history"')[-1].count("Invoice overdue") == 1
soon_start = (datetime.now(timezone.utc) + timedelta(minutes=10)).strftime("%Y-%m-%dT%H:%M")
admin.post("/?p=meetings", "meeting", title="Upcoming reminder fixture", starts=soon_start)
subprocess.run(["php", "bin/workspace-jobs.php"], check=True)
subprocess.run(["php", "bin/workspace-jobs.php"], check=True)
meeting_inbox = json.loads(employee.request("/?p=api&view=inbox&category=meetings"))["items"]
assert sum(item["kind"] == "Meeting starts soon" and "Upcoming reminder fixture" in item["detail"]
           for item in meeting_inbox) == 1

xml = b"""<ENVELOPE><LEDGER NAME="Tally XML customer"><GUID>l-400</GUID><PARENT>Sundry Debtors</PARENT>
<LEDGERMOBILE>+919000000126</LEDGERMOBILE><ADDRESS.LIST><ADDRESS>&#4;Road\xa0No.\x05 1</ADDRESS></ADDRESS.LIST></LEDGER>
<STOCKITEM NAME="Tally XML item"><GUID>p-400</GUID><PARTNO>SKU-407-Q</PARTNO></STOCKITEM><STOCKITEM NAME="" />
<BILLFIXED><BILLNAME>XML invoice</BILLNAME><BILLPARTY>Tally XML customer</BILLPARTY><BILLDATE>20261205</BILLDATE><BILLDUE>20261230</BILLDUE></BILLFIXED><BILLCL>1250.00 Dr</BILLCL></ENVELOPE>"""
preview = admin.accounting_upload("tally", "auto", "tally.xml", xml)
assert "3 records recognized" in preview
assert "3 source records processed" in admin.commit_accounting(preview, "combined")
imports_page = admin.request("/?p=imports")
assert 'data-refresh-section="accounting-summary"' in imports_page and 'id="accounting-upload"' in imports_page
assert "Company records" in imports_page and "Connect TallyPrime" in imports_page
outstanding_xml = admin.request("/?p=bills")
assert "XML invoice" in outstanding_xml
estimated_bill = re.search(r'p=bill&amp;id=(\d+)">XML invoice', outstanding_xml)[1]
estimated_detail = admin.request("/?p=bill&id=" + estimated_bill)
assert "<small>Original amount</small><strong>Not reported</strong>" in estimated_detail
assert "1,250.00 of 1,250.00" not in estimated_detail
assert "Tally XML item" in admin.request("/?p=catalog")
sku_lookup = json.loads(admin.request("/?p=business_lookup&mode=picker&kinds=product&q=sku-407-q"))["items"]
assert sku_lookup and sku_lookup[0]["sku"] == "SKU-407-Q"
product_path = "/?p=catalog_item&id=" + str(sku_lookup[0]["id"])
unicode_stock = ('<ENVELOPE><STOCKITEM NAME="Tally XML item – café"><GUID>p-400</GUID>'
                 '<PARTNO>SKU-407-Q</PARTNO><BASEUNITS>NOS</BASEUNITS></STOCKITEM></ENVELOPE>').encode('utf-16-le')
admin.commit_accounting(admin.accounting_upload("tally", "auto", "tally-unicode.xml", unicode_stock), "combined")
assert "Tally XML item – café" in admin.request(product_path)
updated_item = admin.post(product_path, "business_catalog", record=sku_lookup[0]["id"], company_id=0, kind="product",
                          name="Tally XML item – café", sku="Azenta-SKU-42", category="Laptops", unit="PCS", closing_balance="3 PCS")
assert all(value in updated_item for value in ("Azenta-SKU-42", "Laptops", "3 PCS"))
admin.commit_accounting(admin.accounting_upload("tally", "auto", "tally-unicode.xml", unicode_stock), "combined")
assert all(value in admin.request(product_path) for value in ("Azenta-SKU-42", "Laptops", "3 PCS"))
assert json.loads(admin.request("/?p=business_lookup&mode=picker&kinds=product&q=Azenta-SKU-42"))["items"][0]["id"] == sku_lookup[0]["id"]
android_records = {"User-Agent": "Android AzentaBusiness/1"}
product_mobile = admin.request(product_path, headers=android_records)
assert all(value in product_mobile for value in ("Product identifiers", "Stock and valuation", "Azenta-SKU-42", "3 PCS"))
voucher = b"""<ENVELOPE><VOUCHER VCHTYPE="Sales"><DATE>20261205</DATE><VOUCHERNUMBER>XML invoice</VOUCHERNUMBER>
<PARTYLEDGERNAME>Tally XML customer</PARTYLEDGERNAME><NARRATION>Workstation sale</NARRATION>
<REFERENCE>BUYER-518</REFERENCE><REFERENCEDATE>20261204</REFERENCEDATE><BASICSHIPPEDBY>Fixture carrier</BASICSHIPPEDBY>
<EFFECTIVEDATE>20261206</EFFECTIVEDATE><CREATEDDATE>20261205</CREATEDDATE><CREATEDTIME>10:45:00</CREATEDTIME>
<IRN>FIXTURE-IRN</IRN><EWAYBILLNUMBER>123456789123</EWAYBILLNUMBER>
<ALLINVENTORYENTRIES.LIST><STOCKITEMNAME>Tally XML item</STOCKITEMNAME><BILLEDQTY>1 No</BILLEDQTY><AMOUNT>5000</AMOUNT>
<ACTUALQTY>1 No</ACTUALQTY><GSTCLASSIFICATION>Fixture GST</GSTCLASSIFICATION>
<BATCHALLOCATIONS.LIST><BATCHNAME>FIXTURE-BATCH</BATCHNAME></BATCHALLOCATIONS.LIST></ALLINVENTORYENTRIES.LIST>
<ALLLEDGERENTRIES.LIST><LEDGERNAME>Tally XML customer</LEDGERNAME><AMOUNT>-5000</AMOUNT>
<BILLALLOCATIONS.LIST><NAME>XML invoice</NAME><BILLTYPE>New Ref</BILLTYPE><AMOUNT>-5000</AMOUNT></BILLALLOCATIONS.LIST>
</ALLLEDGERENTRIES.LIST></VOUCHER></ENVELOPE>"""
admin.commit_accounting(admin.accounting_upload("tally", "auto", "invoice.xml", voucher), "combined")
bills_with_voucher = admin.request("/?p=bills")
assert len(re.findall(r'p=bill&amp;id=\d+">XML invoice', bills_with_voucher)) == 1
xml_bill = re.search(r'p=bill&amp;id=(\d+)">XML invoice', bills_with_voucher)[1]
invoice_detail = admin.request("/?p=bill&id=" + xml_bill)
assert "1,250.00 of 5,000.00" in invoice_detail and "<dt>Invoice date</dt><dd>5 Dec 2026</dd>" in invoice_detail
invoice_mobile = admin.request("/?p=bill&id=" + xml_bill, headers=android_records)
assert all(value in invoice_mobile for value in ("Voucher and buyer", "Tax and compliance",
    "Dispatch and transport", "Buyer reference date", "BUYER-518", "Fixture carrier",
    "FIXTURE-IRN", "123456789123", 'data-label="Actual quantity"',
    'data-label="GST classification"', "Fixture GST", "FIXTURE-BATCH"))
later_voucher = voucher.replace(b"XML invoice", b"Later voucher").replace(b"20261205", b"20261207")
admin.commit_accounting(admin.accounting_upload("tally", "auto", "next-invoice.xml", later_voucher), "combined")
all_invoices = admin.request("/?p=bills&filter=all")
assert "Later voucher" in all_invoices and "Balance unknown" in all_invoices
assert "Later voucher" not in admin.request("/?p=bills")
recent_invoices = admin.request("/?p=bills&filter=all&date_type=invoice&date_from=2026-12-06&date_to=2026-12-08")
assert "Later voucher" in recent_invoices and "XML invoice" not in recent_invoices
due_invoices = admin.request("/?p=bills&filter=all&date_type=due&date_from=2026-12-05")
assert "Later voucher" not in due_invoices

xlsx = io.BytesIO()
with zipfile.ZipFile(xlsx, "w") as book:
    book.writestr("xl/worksheets/sheet1.xml", '<worksheet><sheetData>'
                  '<row r="1"><c r="A1" t="inlineStr"><is><t>Product listing</t></is></c></row>'
                  '<row r="2"><c r="A2" t="inlineStr"><is><t>Item ID</t></is></c><c r="C2" t="inlineStr"><is><t>Item Name</t></is></c></row>'
                  '<row r="3"><c r="A3" t="inlineStr"><is><t>ZO-001</t></is></c><c r="C3" t="inlineStr"><is><t>Zoho monitor</t></is></c></row>'
                  '</sheetData></worksheet>')
preview = admin.accounting_upload("zoho", "auto", "zoho.xlsx", xlsx.getvalue())
assert "Zoho monitor" in preview
assert "1 source records processed" in admin.commit_accounting(preview, "product")
assert "Zoho monitor" in admin.request("/?p=catalog")

quote_page = admin.request("/?p=quotes")
product_id = re.search(r'<option value="(\d+)">Lenovo Workstation · Product', quote_page)[1]
customer_id = re.search(r'<option value="(\d+)">Orbit Industries · Customer', quote_page)[1]
created = admin.post("/?p=quotes", "business_create", kind="quote", party=customer_id, product=product_id,
                     title="New workstations", currency="INR", details="Two units", **{"assignees[]": member})
quote_id = re.search(r'name="job" value="(\d+)"', created)[1]
quote_path = "/?p=quote&id=" + quote_id
contacts_csv = ("First Name,Last Name,Phone 1 - Value,E-mail 1 - Value,Organization Name\n"
                "Nisha,Fixture,+91 90000 00198,nisha@example.org,Direct Fixture Supply\n").encode()
for _ in range(2):
    external_contacts = admin.attach_file("/?p=imports&company=0", "business_import", "import", "google-contacts.csv",
                                          contacts_csv, company_id=0, source="google", kind="vendor", currency="INR", sheet=1)
    assert "Google Contacts · Vendor" in external_contacts
    admin.commit_accounting(external_contacts, "vendor")
catalog_search = admin.request("/?p=catalog&source=google&q=Direct+Fixture+Supply")
assert catalog_search.count(">Nisha Fixture</a>") == 1 and "Vendor · Google Contacts" in catalog_search
assert ">Nisha Fixture</a>" not in admin.request("/?p=catalog&source=tally&q=Direct+Fixture+Supply")
assert ">Nisha Fixture</a>" not in outside.request("/?p=catalog&source=google&q=Direct+Fixture+Supply")
external_id = re.search(r'p=catalog_item&amp;id=(\d+)">Nisha Fixture', catalog_search)[1]
assert "Direct Fixture Supply" in admin.request("/?p=catalog_item&id=" + external_id)
external_picker = json.loads(employee.request(f"/?p=business_lookup&mode=picker&job={quote_id}&company=0&kinds=vendor&q=Nisha"))
assert any(str(item["id"]) == external_id and item["sourceLabel"] == "Google Contacts" for item in external_picker["items"])
assert json.loads(employee.request(f"/?p=business_lookup&mode=vendor_contact&job={quote_id}&vendor={external_id}"))["routes"]["Call"] == "tel:+919000000198"
phone_vcard = ("BEGIN:VCARD\r\nVERSION:4.0\r\nFN:Meera Fixture\r\nUID:phone-meera\r\n"
               "TEL:tel:+919000000197\r\nitem1.TEL;PREF=1:tel:+919000000196\r\n"
               "ORG:Mobile Fixture;Procurement\r\nNOTE:Business supplier\r\n contact\r\nEND:VCARD\r\n").encode()
phone_preview = admin.attach_file("/?p=imports&company=0", "business_import", "import", "business-contacts.vcf",
                                  phone_vcard, company_id=0, source="phonebook", kind="vendor", currency="INR", sheet=1)
assert "Phone contacts · Vendor" in phone_preview
admin.commit_accounting(phone_preview, "vendor")
phone_catalog = admin.request("/?p=catalog&source=phonebook&q=Meera+Fixture")
phone_contact = re.search(r'p=catalog_item&amp;id=(\d+)">Meera Fixture', phone_catalog)[1]
assert "Mobile Fixture · Procurement" in admin.request("/?p=catalog_item&id=" + phone_contact)
assert json.loads(employee.request(f"/?p=business_lookup&mode=vendor_contact&job={quote_id}&vendor={phone_contact}"))["routes"]["Call"] == "tel:+919000000196"
prefilled = admin.request(f"/?p=quotes&company=0&for_product={product_id}&for_contact={customer_id}")
assert 'id="new-pricing" open' in prefilled and "Find a teammate" in prefilled
assert f'<option value="{product_id}" selected>Lenovo Workstation' in prefilled
assert f'<option value="{customer_id}" selected>Orbit Industries' in prefilled
vendor_id = re.search(r'<option value="(\d+)">North Vendor · Vendor', created)[1]
second_vendor = re.search(r'<option value="(\d+)">South Vendor · Vendor', created)[1]
vendor_contact = f"/?p=business_lookup&mode=vendor_contact&job={quote_id}&vendor={vendor_id}"
assert json.loads(employee.request(vendor_contact))["routes"]["Call"] == "tel:+919000000124"
outside.request(vendor_contact, expected=422)
employee.post(quote_path, "business_contact_tap", expected=204, kind="quote", job=quote_id, vendor=vendor_id,
              channel="whatsapp", request_id=uuid4().hex)
quote_contact_history = admin.request(quote_path).split('Contact activity', 1)[1].split('</section>', 1)[0]
assert 'WhatsApp · Link tapped' in quote_contact_history and 'North Vendor' in quote_contact_history
assert "Awaiting a current offer" in employee.request(quote_path)
for browser, vendor_id_now, cost, extra, specs in (
    (admin, vendor_id, "10000", None, "32 GB / 1 TB"),
    (employee, vendor_id, "9000", "200", "32 GB / 1 TB"),
    (employee, vendor_id, "11000", None, "64 GB / 1 TB"),
    (admin, second_vendor, "8900", "700", "32 GB / 1 TB"),
):
    browser.post(quote_path, "business_offer", kind="quote", job=quote_id, vendor=vendor_id_now,
                 unit_amount=cost, specs=specs, valid_until="2099-01-01", lead="2 days",
                 **({"unit_extra_cost": extra} if extra else {}))
comparison = employee.request(quote_path)
assert comparison.count("Price discrepancy") == 2
assert "Lowest for this configuration" in comparison and "64 GB / 1 TB" in comparison
assert "INR 8,900.00 quoted + 700.00 extra" in comparison
assert "Lowest current total cost per unit" in comparison and "Current offer" in comparison
assert any(item["kind"] == "Vendor price discrepancy"
           for item in json.loads(employee.request("/?p=api&view=inbox&category=quotations"))["items"])
outside.request(quote_path, expected=422)
admin.post("/?p=quotes", "business_brand", company="Orbit Supply", address="Ahmedabad", tax_id="GST-EXAMPLE", profile_email="sales@example.org")
admin.post("/?p=employee_profile", "employee_profile", name="Alpha", designation="Sales manager")
approve_form = admin.request(quote_path)
offer_id = re.search(r'<option value="(\d+)">North Vendor · INR 9,200.00', approve_form)[1]
admin.post(quote_path, "business_issue", expected=422, kind="quote", job=quote_id,
           customer=customer_id, offer=offer_id, quantity=1, valid_until="2099-01-01")
admin.post(quote_path, "business_select_offer", kind="quote", job=quote_id, offer=offer_id,
           selected_offer=0, details="Team approved the 32 GB configuration.")
approved = employee.request(quote_path)
assert "Supplier offer selected" in approved and "Team approved the 32 GB configuration." in approved
admin.post(quote_path, "business_issue", expected=422, kind="quote", job=quote_id,
           customer=customer_id, offer=0, selling_price="10000", quantity=1, valid_until="2099-01-01")
quote = admin.post(quote_path, "business_issue", kind="quote", job=quote_id, customer=customer_id,
                   offer=offer_id, quantity=2, markup="10", tax_rate="18", valid_until="2099-01-01",
                   terms="Freight included", line_name_19="Setup", line_price_19="250", line_qty_19=1)
document_id = re.search(r'p=quote_document&amp;id=(\d+)', quote)[1]
pdf_path = "/?p=quote_pdf&id=" + document_id
with employee.http.open(BASE + pdf_path) as response:
    assert response.headers.get_content_type() == "application/pdf"
    assert re.search(r'attachment;.*AZ-[0-9]+\.pdf', response.headers["Content-Disposition"], re.I)
    generated_pdf = response.read()
    assert generated_pdf.startswith(b"%PDF-") and len(generated_pdf) > 1000
Browser().request(pdf_path, expected=401)
outside.request(pdf_path, expected=422)
document_path = "/?p=quote_document&id=" + document_id
document = employee.request(document_path)
assert "Orbit Supply" in document and "24,178.20" in document and "Freight included" in document
assert "Sales manager" in document and "Setup" in document
assert "North Vendor" not in document and "9,200.00" not in document
outside.request(document_path, expected=422)
issued = employee.post(document_path, "quote_share_create", quotation=document_id)
key = re.search(r'p=quote_share&amp;key=([0-9a-f]{64})', issued)[1]
recipient_path = "/?p=quote_share&key=" + key
customer = Browser()
recipient = customer.request(recipient_path)
assert "Orbit Supply" in recipient and "24,178.20" in recipient and "Freight included" in recipient
assert "Draft email" not in recipient and "North Vendor" not in recipient and "Pricing request" not in recipient
assert "mailto:billing@example.org?subject=" in issued and "https://wa.me/919000000123?text=" in issued
shipment = {"quotation":document_id,"shipment_revision":"0","details":"Carrier test TRACK-1","request_id":uuid4().hex}
employee.post(document_path, "quote_record_shipment", expected=422, stage="deliver", **shipment)
outside.post("/", "quote_record_shipment", expected=422, stage="dispatch", **shipment)
shipped = employee.post(document_path, "quote_record_shipment", stage="dispatch", **shipment)
assert "Products dispatched" in shipped and "Carrier test TRACK-1" in shipped
assert "Carrier test TRACK-1" not in customer.request(recipient_path)
shipped = employee.post(document_path, "quote_record_shipment", stage="dispatch", **shipment)
assert shipped.count("Carrier test TRACK-1") == 1
shipment_revision = re.search(r'name="shipment_revision" value="(\d+)"', shipped)[1]
delivered = employee.post(document_path, "quote_record_shipment", quotation=document_id, stage="deliver",
                          shipment_revision=shipment_revision, request_id=uuid4().hex, details="Received by customer")
assert "Products delivered" in delivered and "Received by customer" in delivered
assert f'data-contact-quotation="{document_id}"' in issued
employee.post(document_path, "business_contact_tap", expected=204, kind="quote", job=quote_id, vendor=0,
              quotation=document_id, channel="whatsapp", request_id=uuid4().hex)
with customer.http.open(BASE + recipient_path) as response:
    assert response.headers['X-Robots-Tag'] == 'noindex, nofollow, noarchive'
    assert response.headers['Referrer-Policy'] == 'no-referrer'
shared_pdf_path = "/?p=quote_shared_pdf&key=" + key
with customer.http.open(BASE + shared_pdf_path) as response:
    assert response.headers.get_content_type() == "application/pdf"
    assert response.headers['X-Robots-Tag'] == 'noindex, nofollow, noarchive'
    assert response.read().startswith(b"%PDF-")
outside.post("/", "quote_share_revoke", expected=422, quotation=document_id)
admin.post(document_path, "quote_share_revoke", quotation=document_id)
customer.request(recipient_path, expected=404)
customer.request(shared_pdf_path, expected=404)
print("Passed: accounting preview and XLSX, Tally XML, stable invoice refresh, collection promises, workspace isolation, quotation comparison and totals, and private grievance replies.")


# Both companies can use the same source IDs, with shared staff and separate stationery.
company_page = admin.post("/?p=companies", "business_company_create", company_name="Agile Innotech Fixture")
company = re.search(r'name="company_id" value="(\d+)"', company_page)[1]
assert int(company) > 0
assert "Companies" in company_page and "Agile Innotech Fixture" in company_page
admin.post("/?p=companies&company=" + company, "business_brand", company_id=company, return_page="companies",
           company="Agile Innotech Fixture", address="Bengaluru", tax_id="29AAACA0000A1Z5", profile_email="sales@example.org")
second_csv = csv.replace("Invoice INV-44", "Second-company invoice").replace("40000,32000", "80000,75000")
preview = admin.accounting_upload("tally", "combined", "other-company.csv", second_csv.encode(), company=company)
admin.post("/?p=imports&company=" + company, "business_import_commit", expected=422,
           company_id=0, kind="combined", preview=re.search(r'name="preview" value="([^"]+)"', preview)[1])
admin.commit_accounting(preview, "combined", company=company)
company_search = "/?p=business_lookup&q=Second-company+invoice&"
assert not json.loads(admin.request(company_search + "company=0"))["items"]
assert any(row["title"] == "Second-company invoice" and "Agile Innotech Fixture" in row["detail"]
           for row in json.loads(admin.request(company_search + "scope=all"))["items"])
assert not json.loads(outside.request(company_search + "scope=all"))["items"]
first_list = admin.request("/?p=bills")
second_list = admin.request("/?p=bills&company=" + company)
assert not re.search(r'p=bill&amp;id=\d+">Second-company invoice', first_list) and "Invoice INV-44" in first_list
assert "Second-company invoice" in second_list and "75,000.00" in second_list
assert not re.search(r'p=bill&amp;id=\d+">Invoice INV-44', second_list) and "Notifications" in second_list
outside.request("/?p=bills&company=" + company + "1234", expected=422)
staff_name = "Named onboarding director"
staff_page = admin.post("/?p=team", "staff_invite", company_id=company, reissue=0, name=staff_name,
                        role="General manager", designation="Director", responsibilities="Price requests", manager=leader)
staff_token = re.findall(r'token=([a-f0-9]{48})', unescape(staff_page))[-1]
staff = Browser()
staff_fields = dict(token=staff_token, email="director"+suffix+"@example.org", password=password)
staff.post("/?p=join", "join", expected=422, name="Wrong name", **staff_fields)
staff.post("/?p=join", "join", name=staff_name, **staff_fields)
assert json.loads(staff.request("/?p=api"))["user"]["roleLabel"] == "Director"
assert "Second-company invoice" in staff.request("/?p=bills")
assert "Invoice INV-44" not in staff.request("/?p=bills")
assert len(json.loads(staff.request("/?p=business_lookup&scope=all&q=Lenovo"))["companies"]) == 1
Browser().post("/?p=join", "join", expected=422, name=staff_name,
               **(staff_fields | {"email":"used"+suffix+"@example.org"}))
staff_member_name = "Company colleague outside the director's reporting line"
invited = admin.post("/?p=team", "staff_invite", company_id=company, reissue=0, name=staff_member_name,
                     role="Employee", designation="Employee", manager=leader)
company_token = re.findall(r'token=([a-f0-9]{48})', unescape(invited))[-1]
company_member = Browser()
company_member.post("/?p=join", "join", token=company_token, name=staff_member_name,
                    email="companymember"+suffix+"@example.org", password=password)
company_member_id = native(company_member)["user"]
director_id = native(staff)["user"]
staff.post("/", "objective", title="Director assigns within Tekvista", owner=director_id,
           due="2027-03-10", target=1, unit="request")
director_goal = next(row["id"] for row in json.loads(staff.request("/?p=api&view=objectives"))["items"]
                     if row["title"] == "Director assigns within Tekvista")
director_path = f"/?p=objective&id={director_goal}"
director_api = json.loads(staff.request(f"/?p=api&view=objective&id={director_goal}"))
assert company_member_id in {row["id"] for row in director_api["taskAssignees"]}
staff.post(director_path, "task", expected=422, objective=director_goal, owner=member,
           title="Outside the assigned company", due="2027-03-06")
staff.post(director_path, "task", objective=director_goal, owner=company_member_id,
           title="Collect supplier pricing", due="2027-03-06")
assert any(row["kind"] == "Task assigned" and row["category"] == "work" and row["detail"] == "Collect supplier pricing"
           for row in json.loads(company_member.request(f"/?p=native&user={company_member_id}"))["events"])
second_quote_list = admin.request("/?p=quotes&company=" + company)
second_product = re.search(r'<option value="(\d+)">Lenovo Workstation · Product', second_quote_list)[1]
second_customer = re.search(r'<option value="(\d+)">Orbit Industries · Customer', second_quote_list)[1]
assert second_product != product_id
assert json.loads(company_member.request('/?p=api&view=account'))['user']['catalogAccess']
company_catalog = company_member.request('/?p=catalog')
assert 'Agile Innotech Fixture' in company_catalog and 'Add a catalog entry' not in company_catalog
assert 'Lenovo Workstation' in company_member.request('/?p=catalog&q=workstation+lenovo')
company_item = company_member.request(f'/?p=catalog_item&id={second_product}')
assert 'Product details' in company_item and 'Edit product details' not in company_item
assert 'data-refresh-section="catalog-detail"' in company_item
assert json.loads(company_member.request(f'/?p=business_revision&kind=catalog_item&id={second_product}'))['revision'] > 0
company_member.request(f'/?p=catalog_item&id={product_id}', expected=422)
company_member.request(f'/?p=business_revision&kind=catalog_item&id={product_id}', expected=422)
assert not json.loads(company_member.request('/?p=business_lookup&scope=all&q=Azenta-SKU-42'))['items']
company_member.post(f'/?p=catalog_item&id={second_product}', 'business_catalog', expected=422,
                    kind='product', record=second_product, company_id=company, name='Unauthorized edit')
admin.post('/?p=catalog', 'business_company_switch', page='catalog', selected_company=company)
other_session = Browser()
other_session.post('/?p=login', 'login', email=json.loads(admin.request('/?p=api&view=account'))['user']['email'], password=password)
assert '<strong>Agile Innotech Fixture</strong>' in other_session.request('/?p=catalog')
admin.post('/?p=catalog', 'business_company_switch', page='catalog', selected_company=0)
assert '<strong>Agile Innotech Fixture</strong>' not in other_session.request('/?p=catalog')
admin.post("/?p=quotes&company=" + company, "business_create", expected=422, company_id=company,
           kind="quote", party=second_customer, product=product_id, title="Wrong company", currency="INR")
new_quote = admin.post("/?p=quotes&company=" + company, "business_create", company_id=company,
                       kind="quote", party=second_customer, product=second_product, title="Agile workstations",
                       currency="INR", **{"assignees[]": member})
new_job = re.search(r'name="job" value="(\d+)"', new_quote)[1]
new_path = "/?p=quote&id=" + new_job
assert "Agile Innotech Fixture" in employee.request(new_path)
quote_fields = dict(kind="quote", job=new_job, customer=second_customer, offer=0, quantity=1,
                    selling_price="1000", tax_rate="18", tax_mode="CGST_SGST", valid_until="2099-01-01")
employee.post(new_path, "business_issue", expected=422, **quote_fields)
team_lead.post(new_path, "business_assign", kind="quote", job=new_job, can_issue=1, **{"assignees[]": member})
assert json.loads(employee.request(f"/?p=business_lookup&mode=picker&company={company}&kinds=customer,contact&job={new_job}&q=Orbit"))["items"]
employee.post("/?p=employee_profile", "employee_profile", name="Member", designation="Sales associate")
new_doc = employee.post(new_path, "business_issue", **quote_fields)
new_doc_id = re.search(r'p=quote_document&amp;id=(\d+)', new_doc)[1]
new_snapshot = employee.request("/?p=quote_document&id=" + new_doc_id)
assert "Agile Innotech Fixture" in new_snapshot and "29AAACA0000A1Z5" in new_snapshot
assert "CGST (9%)" in new_snapshot and "SGST (9%)" in new_snapshot and "1,180.00" in new_snapshot
assert "Sales associate" in new_snapshot
assert "Orbit Supply" in employee.request(document_path)

# A bill-wise Tally export can group invoice rows under a party name.
grouped = b"Particulars,Ref. No.,Due On,Pending Amount\r\nTally Kerala Supplier,,,\r\n,GR-01,31/12/2026,1500.00\r\nGrand Total,,,1500.00\r\n"
group_preview = admin.accounting_upload("tally", "bill", "tally-payable.csv", grouped, company=company, direction="vendor")
assert "1 source records processed" in admin.commit_accounting(group_preview, "bill", company=company)
assert "Tally Kerala Supplier" in admin.request("/?p=bills&company=" + company)

admin.post("/?p=meetings", "meeting", title="IST scheduling fixture", timezone="Asia/Kolkata",
           starts="2027-01-18T15:45", url="")
assert "18 Jan 2027, 3:45 PM IST" in admin.request("/?p=meetings")
meetings = json.loads(admin.request("/?p=api&view=meetings"))["items"]
assert next(meeting for meeting in meetings if meeting["title"] == "IST scheduling fixture")["starts"] == "2027-01-18 10:15:00"

assert "No Android device is registered" in outside.request("/?p=notifications")
outside.post("/?p=notifications", "notification_test", expected=422)
print("Passed: company isolation, shared assignees, company stationery, GST quote, grouped Tally export, IST meeting, notification diagnostics.")


company_key_page = admin.post("/?p=companies&company=" + company, "business_tally_key", company_id=company)
company_key = re.search(r"'connector_key' => '([a-f0-9]{64})'", unescape(company_key_page))[1]
assert company_key not in admin.request("/?p=companies&company=" + company)
legacy_stock = b'<ENVELOPE><STOCKITEM NAME="Workstation fixture stock"><PARTNO>SYNC-1</PARTNO></STOCKITEM></ENVELOPE>'
admin.commit_accounting(admin.accounting_upload("tally", "product", "legacy.xml", legacy_stock, company=company), "product", company)
stock_lookup = "/?p=business_lookup&mode=picker&kinds=product&q=SYNC-1&company=" + company
legacy_product = json.loads(admin.request(stock_lookup))["items"][0]["id"]
previous_batch = category_alerts(admin, "accounting")[0]["id"]
tally_payload = json.dumps([{"kind":"bill","external_id":"INV-44","name":"Workstation fixture invoice",
                             "currency":"INR","amount":"80000","balance":"74000",
                             "party_id":"C-1","due":"2026-12-31","voucher_guid":"fixture-guid-01"},
                            {"kind":"company","external_id":"fixture-company-profile","name":"Agile Innotech Fixture",
                             "mailing_name":"Agile Regional Office",
                             "logo_base64":"iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1sAAAAASUVORK5CYII=",
                             "registration":"U12345KA2020PTC123456","tax_id":"19AAAAA0000A1Z5","address":"Tally source address","pan":"AAAAA0000A"},
                            {"kind":"product","external_id":"stable-stock-id","name":"Workstation fixture stock",
                             "sku":"SYNC-1","closing_balance":"3 PCS"}]).encode()
def post_tally(company_number, expected, stamp_offset=0, payload=None):
    request = urllib.request.Request(BASE + "/?p=tally_sync", tally_payload if payload is None else payload, headers={
        "Content-Type":"application/json","X-Azenta-Workspace":org,"X-Azenta-Company":str(company_number),
        "X-Azenta-Timestamp":str(int(time.time()) + stamp_offset),"X-Azenta-Connector-Key":company_key})
    try:
        response = urllib.request.urlopen(request, timeout=8)
    except urllib.error.HTTPError as error:
        response = error
    assert response.status == expected, (response.status,response.read())
    return json.load(response)
assert post_tally(company, 200) == {"records":3}
profile_after_sync = admin.request("/?p=companies&company=" + company)
assert "U12345KA2020PTC123456" in profile_after_sync
quotation_profile, tally_profile = profile_after_sync.split("Company details from Tally", 1)
assert "29AAACA0000A1Z5" in quotation_profile and "Tally source address" not in quotation_profile
assert "Saved for quotations" in quotation_profile
assert all(text in tally_profile for text in ("Tally source address", "AAAAA0000A", "19AAAAA0000A1Z5", "Agile Regional Office"))
assert "Suggested next actions" in admin.request("/?p=business&company=" + company)
batch, earlier_batch, *_ = category_alerts(admin, "accounting")
assert batch["kind"] == "Accounting data updated"
assert "1 product, 1 invoice" in batch["detail"] and earlier_batch["id"] == previous_batch
assert category_alerts(outside, "accounting") == []
assert category_alerts(company_member, "accounting")[0]["kind"] == "Accounting data updated"
assert "Invoice imported" not in [item["kind"] for item in category_alerts(admin, "collections")]
assert [record["id"] for record in json.loads(admin.request(stock_lookup))["items"]] == [legacy_product]
assert post_tally(company, 200, 20) == {"records":3}
assert category_alerts(admin, "accounting")[0]["id"] == batch["id"]
assert post_tally(0, 401)["error"]
assert "74,000.00" in admin.request("/?p=bills&company=" + company)
assert "Workstation fixture invoice" not in admin.request("/?p=bills")
report = json.loads(tally_payload)[0] | {"tally_outstanding_report":True,"tally_outstanding_unconfirmed":False}
marker = {"kind":"sync_status","external_id":"tally-outstanding-v1","outstanding_count":1}
assert post_tally(company, 200, payload=json.dumps([report,marker]).encode()) == {"records":2}
empty_marker = marker | {"outstanding_count":0}
assert post_tally(company, 200, payload=json.dumps([empty_marker]).encode()) == {"records":1}
review = admin.request("/?p=bills&company=" + company + "&filter=reconcile")
assert "Workstation fixture invoice" in review and "74,000.00" in review
assert post_tally(company, 200, 1, payload=json.dumps([report,marker]).encode()) == {"records":2}
assert "Workstation fixture invoice" not in admin.request("/?p=bills&company=" + company + "&filter=reconcile")
history_marker = {"kind":"sync_status","external_id":"tally-history-v1"}
history_bill = {key: value for key, value in json.loads(tally_payload)[0].items() if key not in ("balance", "due")}
history_bill |= {"balance_unavailable":True,"details":"Backfilled voucher detail","invoice_date":"2026-12-01",
                 "voucher_type":"sales","voucher_number":"INV-44",
                 "lines":[{"name":"Tally invoice fixture line","quantity":"2 EA","hsn":"8471","rate":"40000/EA",
                           "amount":"80000","discount":"0","gst_rate":"18"}]}
def sync_summary():
    page = admin.request("/?p=imports&company=" + company)
    return re.search(r"Accepted batches in the last 24 hours: ([\d,]+)", page).group(1)
regular_count = sync_summary()
assert post_tally(company, 200, payload=json.dumps([history_bill,history_marker]).encode()) == {"records":2}
assert sync_summary() == regular_count
receipts_mobile = admin.request("/?p=imports&company=" + company, headers=android_records)
assert "Historical invoice backfill" in receipts_mobile and "Confirmed outstanding snapshot" in receipts_mobile
assert "74,000.00" in admin.request("/?p=bills&company=" + company)
assert "Workstation fixture invoice" not in admin.request("/?p=bills&company=" + company + "&filter=reconcile")
assert post_tally(company, 422, payload=json.dumps([report,history_marker]).encode())["error"]
def upload_tally_pdf(number, expected):
    request = urllib.request.Request(BASE + "/?p=tally_invoice_pdf", b"%PDF-1.4\n%%EOF\n", headers={
        "Content-Type":"application/pdf", "X-Azenta-Workspace":org,"X-Azenta-Company":str(number),
        "X-Azenta-Timestamp":str(int(time.time())),"X-Azenta-Connector-Key":company_key,
        "X-Azenta-Voucher-Guid":"fixture-guid-01"})
    try:
        response = urllib.request.urlopen(request, timeout=8)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        assert response.status == expected
        return json.load(response)
assert upload_tally_pdf(0, 401)["error"]
auto_invoice_pdf = upload_tally_pdf(company, 200)["document"]
assert upload_tally_pdf(company, 200)["document"] == auto_invoice_pdf
assert "Original Tally PDFs are available for 1 of these records." in admin.request("/?p=imports&company=" + company)
outside.request(f"/?p=invoice_file&id={auto_invoice_pdf}", expected=404)
invoice_list = admin.request("/?p=bills&company=" + company)
fixture_path = unescape(re.search(r'href="(/\?p=bill&amp;id=\d+)"[^>]*>\s*Workstation fixture invoice', invoice_list)[1])
fixture_job = fixture_path.split("id=")[1]
preview_path = "/?p=invoice_preview&id=" + fixture_job
assert "Preview A4 invoice copy" in admin.request(fixture_path)
with admin.http.open(BASE + preview_path, timeout=10) as response:
    assert response.headers["Content-Disposition"].startswith("inline;")
    assert response.headers.get_content_type() == "application/pdf" and response.read().startswith(b"%PDF-")
assert "Generated from Tally data" not in admin.request(fixture_path)
outside.request(preview_path, expected=422)
generated_page = admin.post(fixture_path, "business_invoice_generate", job=fixture_job)
generated_id = re.search(r'p=invoice_file&amp;id=(\d+)&amp;name=Azenta-Invoice-Copy-INV-44.pdf', generated_page)[1]
assert "Generated from Tally data" in generated_page and "Original Tally export" in generated_page
assert generated_page.index("Original Tally export") < generated_page.index("Generated from Tally data")
assert all(value in generated_page for value in ["₹40,000.00/EA", "₹80,000.00", "18%", "0%"])
retry_page = admin.post(fixture_path, "business_invoice_generate", job=fixture_job)
assert retry_page.count("Azenta-Invoice-Copy-INV-44.pdf") == generated_page.count("Azenta-Invoice-Copy-INV-44.pdf")
with admin.http.open(BASE + "/?p=invoice_file&id=" + generated_id, timeout=10) as response:
    assert response.headers.get_content_type() == "application/pdf" and response.read().startswith(b"%PDF-")
with admin.http.open(BASE + f"/?p=invoice_file&id={auto_invoice_pdf}&preview=1", timeout=10) as response:
    assert response.headers["Content-Disposition"].startswith("inline;") and response.read().startswith(b"%PDF-")
outside.request("/?p=invoice_file&id=" + generated_id, expected=404)
missing_pdf = history_bill | {"external_id":"AUTO-PDF-01","name":"Scheduled voucher PDF",
                             "voucher_guid":"fixture-guid-scheduled","voucher_number":"AUTO-PDF-01"}
assert post_tally(company, 200, payload=json.dumps([missing_pdf,history_marker]).encode()) == {"records":2}
for _ in range(2):
    subprocess.run(["php", "bin/workspace-jobs.php", "--invoice-pdf-only"], check=True)
auto_path = unescape(re.search(r'href="(/\?p=bill&amp;id=\d+)"[^>]*>\s*Scheduled voucher PDF',
                               admin.request("/?p=bills&filter=all&company=" + company))[1])
auto_page = admin.request(auto_path)
assert auto_page.count('name=Azenta-Invoice-Copy-AUTO-PDF-01.pdf') == 1 and "Generated from Tally data" in auto_page
admin.post("/?p=companies&company=" + company, "business_tally_revoke", company_id=company)
assert post_tally(company, 401)["error"]
print("Passed: one-time Tally key, company-specific sync and key revocation.")

catalog_fixture = ("kind,external_id,name\n" + "".join(f"product,PAGER-{idx:02},Pagination fixture {idx:02}\n" for idx in range(23))).encode()
catalog_preview = admin.accounting_upload("tally", "product", "pagination.csv", catalog_fixture, company=company)
admin.commit_accounting(catalog_preview, "product", company=company)
catalog_url = f"/?p=catalog&company={company}&q=Pagination+fixture&filter=product"
catalog_one = admin.request(catalog_url + "&page=1&size=10")
catalog_two = admin.request(catalog_url + "&page=2&size=10")
catalog_last = admin.request(catalog_url + "&page=999999&size=10")
assert "Page 1 of 3" in catalog_one and "1–10 of 23" in catalog_one
assert "23 matching records" in catalog_one and "Clear filters" in catalog_one and 'data-business-refresh-button' in catalog_one
assert "Page 2 of 3" in catalog_two and "11–20 of 23" in catalog_two
assert "Page 3 of 3" in catalog_last and "21–23 of 23" in catalog_last
assert 'rel="prev"' not in catalog_one and 'rel="next"' not in catalog_last
assert all(f"Pagination fixture {index:02}" in catalog_two for index in range(3, 13))
assert "Pagination fixture 02" not in catalog_two and "Pagination fixture 13" not in catalog_two
assert "Page 1 of 1" in admin.request(catalog_url + "&size=50")
assert "0 results" in admin.request(catalog_url.replace("Pagination+fixture", "Unmatchedfixture") + "&page=400")
csrf= native(admin)["csrf"]
for index in range(13):
    admin.request("/", dict(action="task", csrf=csrf, objective=goal, owner=member, title=f"Paging task {index:02}",
                            due="2027-03-06", priority="Urgent"))
tasks_url = "/?p=api&view=tasks&filter=Urgent&q=Paging+task&size=10"
task_pages = [json.loads(employee.request(tasks_url + "&page=" + str(page))) for page in (1, 2)]
assert [page["pagination"]["total"] for page in task_pages] == [13, 13]
assert [len(page["items"]) for page in task_pages] == [10, 3]
assert 'Page 2 of 2' in employee.request("/?p=tasks&filter=Urgent&q=Paging+task&size=10&page=2")
assert not ({item["id"] for item in task_pages[0]["items"]} & {item["id"] for item in task_pages[1]["items"]})
inbox_one = json.loads(employee.request("/?p=api&view=inbox&category=chat&size=10&page=1"))
inbox_two = json.loads(employee.request("/?p=api&view=inbox&category=chat&size=10&page=2"))
assert inbox_one["pagination"]["total"] == inbox_two["pagination"]["total"] > 10
assert inbox_one["items"][-1]["id"] > inbox_two["items"][0]["id"]
history = json.loads(employee.request("/?p=api&view=meetings&group=history&page=1&size=10"))
upcoming = json.loads(employee.request("/?p=api&view=meetings&group=upcoming&page=1&size=10"))
assert history["pagination"]["total"] >= 1 and all(item["past"] for item in history["items"])
assert upcoming["pagination"]["total"] >= 1 and not any(item["past"] for item in upcoming["items"])
focused = json.loads(employee.request(f"/?p=api&view=meetings&group=upcoming&page=1&size=10&id={meeting}"))
assert focused["items"][0]["id"] == int(meeting) and focused["items"][0]["past"]
print("Passed: filtered pagination, page sizes, total and last-page bounds, chat history, tasks and inbox.")

invoice_list = "/?p=bills&company=0"
assert 'form="bulk-collections-form"' in admin.request(invoice_list)
batch = {"company_id": 0, "bills[]": [bill, xml_bill], "assignees[]": [member, native(workspace_admin)["user"]]}
admin.post(invoice_list, "business_assign_bills", **batch)
admin.post(invoice_list, "business_assign_bills", **batch)
assert sum(item["kind"] == "Collections assignments updated" for item in category_alerts(employee, "collections")) == 1
xml_path = "/?p=bill&id=" + xml_bill
assert "Collections team updated" in employee.request(xml_path)
company_bill = re.search(r'p=bill&amp;id=(\d+)">Second-company invoice', second_list)[1]
admin.post(invoice_list, "business_assign_bills", expected=422, **(batch | {"bills[]": [xml_bill, company_bill]}))
collection = dict(kind="bill", job=xml_bill, method="WhatsApp", outcome="Reached",
                  contact_person="Receivables desk", contact_at="2026-12-08T11:30",
                  next_contact_at="2026-12-18T15:00", details="Customer will confirm the bank reference.", request_id=uuid4().hex)
employee.post(xml_path, "business_followup", **collection)
employee.post(xml_path, "business_followup", **collection)
workspace_admin.post(xml_path, "business_followup", **(collection | {"details": "Customer shared the remittance advice.", "request_id": uuid4().hex}))
audit = team_lead.request(xml_path)
assert audit.count("Customer will confirm the bank reference.") == 1
assert "Latest collection update" in audit and "Next follow-up" in audit
assert "Customer shared the remittance advice." in audit and "18 Dec 2026, 3:00 PM IST" in audit
assert any(item["kind"] == "Collection follow-up" and item["destination"] == xml_path
           for item in category_alerts(employee, "collections"))
now_ist = datetime.now(timezone(timedelta(hours=5, minutes=30)))
overdue_callback = dict(kind="bill", job=xml_bill, method="Phone", outcome="Callback requested",
                        contact_at=(now_ist - timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M"),
                        next_contact_at=(now_ist - timedelta(hours=1)).strftime("%Y-%m-%dT%H:%M"),
                        details="Call the billing desk again.", request_id=uuid4().hex)
employee.post(xml_path, "business_followup", **overdue_callback)
due_queue = "/?p=bills&company=0&filter=followup_due"
invoice_link = f'p=bill&amp;id={xml_bill}'
def in_due_queue(browser):
    page = browser.request(due_queue)
    return invoice_link in page.split('aria-label="Invoices">', 1)[-1].split("</table>", 1)[0] if 'aria-label="Invoices">' in page else False

assert in_due_queue(employee)
assert not in_due_queue(outside)
assert "collection follow-ups due" in employee.request("/?p=business&company=0")
employee.post(xml_path, "business_followup", **(overdue_callback | {
    "next_contact_at": (now_ist + timedelta(days=1)).strftime("%Y-%m-%dT%H:%M"), "request_id": uuid4().hex
}))
assert not in_due_queue(employee)

composer = "/?p=quote_create&company=0"
android = {"User-Agent": "Android AzentaBusiness/1"}
assert "Generate quotation" in admin.request("/?p=quotes&company=0", headers=android)
assert "Complete your employee profile" in team_lead.request(composer, headers=android)
employee.request(composer, expected=422)
assert "Generate A4 quotation" in admin.request(composer, headers=android)
manual = {"company_id": 0, "product": product_id, "customer": customer_id, "offer": 0, "selling_price": "1500",
          "currency": "INR", "quantity": 2, "valid_until": "2099-01-01", "assignees[]": member, "issue_request": uuid4().hex}
manual_page = admin.post(composer, "business_direct_quote", **manual)
manual_id = re.search(r'name="quotation" value="(\d+)"', manual_page)[1]
retried = admin.post(composer, "business_direct_quote", **manual)
assert f'name="quotation" value="{manual_id}"' in retried and "3,000.00" in retried
manual_path = "/?p=quote_document&id=" + manual_id
assert "Preview A4 PDF" in employee.request(manual_path, headers=android)
delivery = dict(quotation=manual_id, method="Email", contact_person="buyer@example.org",
                contact_at="2026-12-08T12:45", details="Buyer confirmed receipt.", request_id=uuid4().hex)
assert "Buyer confirmed receipt." in employee.post(manual_path, "quote_record_delivery", **delivery)
assert admin.request(manual_path).count("Buyer confirmed receipt.") == 1
assert employee.post(manual_path, "quote_record_delivery", **delivery).count("Buyer confirmed receipt.") == 1
assert sum(item["kind"] == "Quotation delivery recorded" and item["destination"] == manual_path
           for item in category_alerts(admin, "quotations")) == 1
outside.request(manual_path, expected=422)
print("Passed: bulk assignments, shared remarks, supplier approval, direct Android quotation, and delivery alerts.")

android_dir = Path("public/android")
manifest = android_dir / "release.json"
fixture = android_dir / "azenta-99.apk"
android_dir.mkdir(exist_ok=True)
Browser().request("/?p=release_dispatch", expected=405)
Browser().request("/?p=release_dispatch", {"probe":"1"}, expected=401)
saved_manifest = manifest.read_bytes() if manifest.exists() else None
if saved_manifest is not None and json.loads(saved_manifest) == {"delivery": "paused"}:
    assert json.loads(Browser().request("/android/release.json")) == {"delivery": "paused"}
    paused_page = Browser().request("/?p=app_update")
    assert "Android downloads are temporarily unavailable" in paused_page
    assert "Download Azenta for Android" not in paused_page
    Browser().request("/?p=android_download&v=99", expected=404)
    before_updates = category_alerts(admin, "updates")
    subprocess.run(["php", "bin/workspace-jobs.php", "--release-only"], check=True)
    assert category_alerts(admin, "updates") == before_updates
if (saved_manifest is None or json.loads(saved_manifest) == {"delivery": "paused"}) and not fixture.exists():
    try:
        fixture.write_bytes(b"fixture")
        manifest.write_text(json.dumps({"versionCode":99,"delivery":"paused"}))
        Browser().request("/?p=android_download&v=99", expected=404)
        manifest.write_text(json.dumps({"versionCode": 99, "versionName": "1.99", "delivery": "review"}))
        for _ in range(2):
            subprocess.run(["php", "bin/workspace-jobs.php", "--release-only"], check=True)
        updates = json.loads(admin.request("/?p=api&view=inbox&category=updates"))
        assert sum(row["destination"] == "/?p=app_update&id=99" for row in updates["items"]) == 1
        assert "android_download&amp;v=99" in Browser().request("/?p=app_update")
        request = urllib.request.Request(BASE + "/?p=android_download&v=99", headers={"Range":"bytes=2-"})
        with urllib.request.urlopen(request, timeout=10) as response:
            assert response.status == 206 and response.headers["Content-Range"] == "bytes 2-6/7"
            assert response.read() == b"xture"
        request = urllib.request.Request(BASE + "/?p=android_download&v=99", headers={"Range":"bytes=7-"})
        try:
            urllib.request.urlopen(request, timeout=10)
            raise AssertionError("Out-of-range resume accepted")
        except urllib.error.HTTPError as error:
            assert error.status == 416 and error.headers["Content-Range"] == "bytes */7"
        alert_id = next(row["id"] for row in updates["items"] if row["destination"] == "/?p=app_update&id=99")
        admin.request("/", {"action":"device","csrf":updates["csrf"],"token":"report-fixture-" + suffix,
                           "app_version":98,"release_channel":0,"release_alert":alert_id}, expected=204)
        diagnostics = admin.request("/?p=notifications")
        assert "Blocked on device" in diagnostics and "Release alert posted" in diagnostics
        newer_fixture = android_dir / "azenta-100.apk"
        try:
            manifest.write_text(json.dumps({"versionCode":100,"versionName":"1.100","delivery":"review"}))
            newer_fixture.write_bytes(b"newer fixture")
            subprocess.run(["php", "bin/workspace-jobs.php", "--release-only"], check=True)
            update_alerts = category_alerts(admin, "updates")
            assert next(row for row in update_alerts if row["destination"] == "/?p=app_update&id=99")["read_at"] is not None
            assert next(row for row in update_alerts if row["destination"] == "/?p=app_update&id=100")["read_at"] is None
        finally:
            newer_fixture.unlink(missing_ok=True)
    finally:
        fixture.unlink(missing_ok=True)
        if saved_manifest is None:
            manifest.unlink(missing_ok=True)
        else:
            manifest.write_bytes(saved_manifest)

chat_path = "/?p=chat_files&id=" + str(member)
message_file = dict(recipient=member, nonce=uuid4().hex, return_to="chat_files")
payload = b"Private test chat attachment."
for retry in range(2):
    sent = admin.attach_file(chat_path, "chat_file_send", "chat_file", "worksheet.txt", payload, **message_file)
    assert sent.count("worksheet.txt</a>") == 1
assert "match its filename" in admin.attach_file(chat_path, "chat_file_send", "chat_file", "spoofed.pdf",
                                                 payload, expected=422, **(message_file | {"nonce": uuid4().hex}))
received_chat = employee.request("/?p=chat_files&id=" + str(leader))
chat_file = re.search(r'p=chat_file&amp;id=(\d+)&amp;name=worksheet.txt', received_chat)[1]
download = "/?p=chat_file&id=" + chat_file
assert employee.request(download).encode() == payload
outside.request(download, expected=404)
Browser().request(download, expected=404)
chat_json = json.loads(employee.request("/?p=api&view=chat&peer=" + str(leader)))
assert any(row.get("file_name") == "worksheet.txt" for row in chat_json["messages"])
assert any(row["title"] == "worksheet.txt" for row in json.loads(employee.request("/?p=business_lookup&scope=all&q=worksheet.txt"))["items"])
assert not json.loads(outside.request("/?p=business_lookup&scope=all&q=worksheet.txt"))["items"]

invoice_pdf = b"%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n"
invoice_page = admin.attach_file(bill_path, "business_invoice_file", "invoice_file", "invoice.pdf", invoice_pdf, job=bill)
invoice_file = re.search(r'p=invoice_file&amp;id=(\d+)&amp;name=invoice.pdf', invoice_page)[1]
download = "/?p=invoice_file&id=" + invoice_file
assert employee.request(download).encode() == invoice_pdf
outside.request(download, expected=404)
assert "invoice.pdf" in employee.request(bill_path, headers=android)
share_page = employee.post(bill_path, "business_invoice_share", invoice_file_id=invoice_file)
assert "24-hour customer link created." in share_page
assert f'id="invoice-document-{invoice_file}"' in share_page
key = re.search(r'p=invoice_shared_pdf(?:&amp;|&)key=([a-f0-9]{64})', share_page)[1]
customer_path = "/?p=invoice_shared_pdf&key=" + key
assert Browser().request(customer_path).encode()==invoice_pdf
employee.post(bill_path, "business_invoice_note", kind="bill", job=bill, details="Send the PDF after verification.", request_id=uuid4().hex)
assert "Send the PDF after verification." in admin.request(bill_path)
employee.post(bill_path, "business_invoice_revoke", invoice_file_id=invoice_file)
Browser().request(customer_path, expected=404)
print("Passed: private chat file transfer, duplicate retry, file validation and assigned invoice documents.")
