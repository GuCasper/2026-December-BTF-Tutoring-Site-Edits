# MiniBridge chat logs

The room API creates one subfolder per table (`TABLE-1` through `TABLE-4`) and
appends human-readable chat lines to `YYYY-MM-DD HH:mm.txt`, using
`America/Toronto` time. For example, a Linux host stores messages received during
14:35 on October 2, 2026 in `TABLE-1/2026-10-02 14:35.txt`.

Windows does not permit a colon in a filename, so local Windows servers use
`YYYY-MM-DD HH-mm.txt`. Each line contains the full date, seconds, timezone
offset, seat, player name, and message. Do not delete the `.htaccess` file; it
prevents Apache from serving these logs directly.

The room keeps the latest 100 messages for its current players and viewers.
Messages continue across boards. When an unused table is released after five
minutes, its visible conversation is cleared; saved TXT logs remain intact.
