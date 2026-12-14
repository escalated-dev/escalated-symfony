# Poll IMAP mail

Install ext-imap on the worker and supply a dedicated mailbox with implicit TLS and a trusted certificate. Schedule a job that injects `Escalated\Symfony\Mail\Inbound\ImapPoller`. The bundle does not start polling automatically.

```php
$result = $poller->poll($host, $username, $password, 'INBOX', 993, 25, $saveAttachments);
```

Keep credentials in the host secret store and use the existing inbound signing and sender authentication settings. Run one poll at a time per mailbox. The batch limit is 1 to 100 unread messages. The size limit is 10 MiB. Review oversized and persistently unread messages separately.

The callback receives the inbound message and the processing result. Validate filenames, types and sizes and save attachments idempotently by message ID and part index. Throw an exception on failure. A missing callback leaves deliveries with files unread. The poller sets Seen after handling and storage. It never deletes messages. If the Message-ID is missing, the receipt uses an ID based on the server, account, folder, UIDVALIDITY and UID.
