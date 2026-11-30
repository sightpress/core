# Consent, notices on forms and the age confirmation (GD-7)

**What:** forms that ask for personal data say what it is for and link to the Privacy Policy. What people agree to is
kept with the version of the text, and they can withdraw it. A site can ask people who sign up to confirm their age.
None of this is legal advice.

**Notices:** on *Create an account*, accepting an invitation, the contact form, *My account* (details and picture) and
*Your mobile number*. Screen readers read the notice with the button that sends the form.

**The Privacy Policy page:** *Settings → Privacy → Privacy Policy page* (needs `privacy.manage`). Until someone chooses,
it is the Privacy page the site was made with. The link shows only to people who can open the page.

**Consent:** *My account → Your data → What you agreed to* lists each consent, when it was given and the version of the
text, with **Withdraw your consent**. Text notifications stop at once. Unticking *Send me text messages*, removing the
number and replying STOP withdraw it too; replying START gives it again. Nothing is ever ticked for the person.

**Age confirmation:** *Site settings → Change who can sign up → Ask people to confirm their age* (off), with the youngest
age (13 to 21, 13 suggested). People must tick "I am 13 or older" to create an account. The answer isn't kept.
Sites aimed at children need more than this: see the ICO's Children's code.

**For developers:** register a `ConsentPurpose` and use `SightPress\Module\Privacy\ConsentManager`: `record()` with the
version of the text shown, `hasConsented()` before doing it, `withdraw()`. Core's own texts: `TextConsent::VERSION`
changes whenever its words do. ADR-0083.

**Code and tests:** `src/Infrastructure/Privacy/ConsentRecords.php`, `SiteConsent.php`, `src/Privacy/Consent/`,
`src/Privacy/Contract/PolicyPage.php`, `tests/Integration/Privacy/NoticesTest.php`.
