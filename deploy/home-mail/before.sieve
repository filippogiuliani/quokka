# Before each person's own rules (Quokka writes those). fetchmail delivers to "address+something" to say where an
# email came from (fetchmailrc): here that becomes a label or a folder.
require ["envelope", "subaddress", "imap4flags", "fileinto"];

# the provider's Spam folder, fetched as main+junk: into Junk, and nothing else (no rule, no automatic reply)
if envelope :detail "to" "junk" {
  fileinto "Junk";
  stop;
}

# a mailbox merged into another (fetchmail delivers it as main+name): the label Quokka shows as a chip, the same
# keyword the worker's merge uses. One block per merged mailbox, e.g.:
#if envelope :detail "to" "mario" {
#  addflag "mailbox:mario@example.it";
#}
