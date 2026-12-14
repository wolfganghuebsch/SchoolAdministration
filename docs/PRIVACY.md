# Data protection

The plugin ships no personal data: the demo class list (`resources/demo/`) and the sample letter are invented, all mail addresses end in `.example`.

An ignored field (per record or for all) is not used: `SourceRepository::getTable(..., withoutIgnored: true)` leaves it empty for recipients, letters, accounts and mails while the cell still has the checked value; saving decisions in the check marks the accounts outdated ("Aktualisieren" in step 3 before printing). "Always ignore this value" (plausibility check) stores only the SHA-1 hash of the cell value, never the value (0.26.0, DB step 40 dropped `ignored_value`); ignored columns and rows keep their header or "<source id>:<line>" in `ignored_ref`. The retention run deletes these rows together with the data sources (all entries with a date before the deadline).

Start passwords of letters and the reminder mail: format and length set in Administration › Accounts & access (default 6 digits; or letters and digits); if the ILIAS password policy rejects it, a password following the policy is used (the form says whether it fits). "Print" is a POST form; the new passwords are planned while the letters are built and set only after the file was created successfully, on an error nothing changes.
