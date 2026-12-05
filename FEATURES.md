# Azenta feature catalog

These are working capabilities in the current web and Android implementation. Android screens are native Java views. Web and Android share the PHP/MySQL service and its access rules. Items marked **Web** are currently web-only; **Android** identifies a native Android interaction.

## Workspace access and administration

1. Create an organization workspace.
2. Sign in with email and password.
3. Sign out and clear the Android session.
4. Recover an account with its single-use recovery code.
5. Change a password after confirming the current password.
6. Accept an email-bound invitation.
7. Invite a teammate by email. **Web**
8. Use time-limited invitations.
9. Start with a 14-day trial workspace.
10. See the current plan, expiry date and seat usage.
11. Enforce the licensed seat limit when inviting or reactivating people.
12. Manage organization licenses and seats across workspaces. **Platform admin, Web**
13. Use six workspace roles: Employee, Team lead, Manager, Senior manager, General manager and Admin.
14. Assign a reporting manager.
15. View a reporting directory scoped to the signed-in person's reporting tree.
16. Change a member's role. **Admin, Web**
17. Reassign a member's manager. **Admin, Web**
18. Disable or reactivate a member. **Admin, Web**
19. Prevent reporting cycles and invalid manager-role relationships.
20. Keep organization data isolated across workspace accounts.
21. Restrict objective, task and file access to the reporting tree and assigned work.

## Objectives, tasks and accountability

22. See active, overdue and completed work on the dashboard. **Web, Android**
23. Create an objective with a measurable target and unit. **Web, Android**
24. Assign an objective owner from the visible team. **Web, Android**
25. Set and review an objective deadline. **Web, Android**
26. Open objective details from dashboards and task lists. **Web, Android**
27. Record numeric progress with a note. **Web, Android**
28. Review a timestamped progress history. **Web, Android**
29. Edit objective title, owner, target, unit and deadline. **Web**
30. Assign tasks to visible teammates. **Web, Android**
31. Set a task deadline. **Web, Android**
32. Move a task between Planned, In progress, Blocked and Done. **Web, Android**
33. Reassign a task when permitted by the reporting relationship. **Web**
34. Keep task status and assignee change history. **Web**
35. Search tasks by title, objective or teammate. **Android**
36. Filter tasks by Open, Today, Overdue, Blocked, Done or All. **Android**
37. Review visible team workload by assignee. **Web**
38. Surface blocked tasks in a needs-attention list. **Web**
39. Sort tasks and objectives by deadline.

## Conversation, meetings and updates

40. Send a workspace-wide chat message. **Web, Android**
41. Send a private one-to-one message. **Web, Android**
42. Browse recent chat history. **Web, Android**
43. Avoid duplicate chat sends after a network retry using a message nonce.
44. Refresh Android chat while open.
45. Use optional private WebSocket message signals when configured. **Web**
46. Fall back to periodic message checks when the WebSocket is unavailable. **Web**
47. Schedule a meeting with title, UTC time and agenda. **Web, Android**
48. Add an optional HTTPS meeting link. **Web, Android**
49. Record meeting minutes. **Host or reporting manager, Web**
50. Respond Going, Tentative or Declined to a meeting. **Web, Android**
51. Review meeting attendance responses. **Web**
52. Add a meeting to the device calendar. **Android**
53. Receive assignment, chat and meeting activity alerts.
54. Mark one activity alert read or mark the inbox read. **Web, Android**
55. Open the related objective, chat or meeting from an alert. **Android**

## Documents, native Android and release

56. Upload a document to an objective. **Web, Android**
57. Upload a new document revision while retaining earlier versions. **Web, Android**
58. Limit document uploads to 8 MB.
59. Download objective files after server-side access checks. **Web, Android**
60. Approve a submitted document. **Owner or reporting manager, Web**
61. Request changes with reviewer feedback. **Owner or reporting manager, Web**
62. Use native Android sign-in, workspace registration, invitation and recovery forms. **Android**
63. Use native Android dashboard, target, task, chat, meeting, directory, inbox and account screens. **Android**
64. Receive Android system notifications through FCM, with work, chat and meeting notification channels. **Android**
65. Keep user accounts, messages, permissions and files on Azenta's MilesWeb PHP/MySQL service; FCM carries only a wake-up signal.
66. Download versioned, signed Android releases and install them through Android's user-approved package installer. **Android**
67. Apply PHP web updates from the deployment pipeline without reinstalling the Android app.
68. Use Manrope, teal colors, squared panels and compact mobile navigation in both clients.
69. Discuss individual tasks in a shared thread with author names and timestamps. **Web, Android**
70. Add detailed task instructions and view them in the task discussion. **Web, Android**
71. Set a task priority and display it alongside task status and deadline. **Web, Android**
72. Rename or reschedule an assigned task when you manage its objective. **Web, Android**
73. Filter for urgent open tasks. **Android**
74. Browse earlier messages in a native conversation without losing your scroll position. **Android**
75. Keep a separate draft for each conversation during the signed-in session. **Android**
76. Receive new chat messages while typing, with the composer anchored above the keyboard. **Android**
77. Filter activity to unread events and see the full unread count. **Web, Android**

## Scope notes

Background push needs the Firebase Android app configuration in the release secret and a Firebase service-account file stored outside the public web root in the private MilesWeb config. Firebase is a delivery transport here, not the system of record. Native Android app updates require Android's installer approval; a native binary cannot silently self-replace. Chat video calling, email delivery and subscription billing are not included without separate providers.
