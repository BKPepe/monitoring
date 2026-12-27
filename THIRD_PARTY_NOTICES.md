# Third-party notices

The MIT license in `LICENSE` covers the code written for this repository. The
components below come with it under their own licenses.

| Component | Where | Version | License |
| --- | --- | --- | --- |
| [PHPMailer](https://github.com/PHPMailer/PHPMailer) | `status/lib/` of the released package and of a server (`PHPMailer.php`, `SMTP.php`, `Exception.php`) | the `VERSION` in `PHPMailer.php` | [LGPL-2.1](https://www.gnu.org/licenses/old-licenses/lgpl-2.1.html) |
| [Saira Condensed](https://github.com/Omnibus-Type/Saira) | `apps/monitor/src/assets/fonts/` (two weights, Latin and Latin Extended) | the copy Google Fonts serves | [OFL-1.1](apps/monitor/src/assets/fonts/OFL-SairaCondensed.txt) |

The three files are unchanged copies of upstream. The copyright notices stay
in the file headers, the license is next to them in `LICENSE`, and the files
can be replaced with any other copy of the same library. The repository does
not hold them, `scripts/assemble-php-lib.sh` fetches the version
`scripts/php-lib/composer.lock` pins.

Saira Condensed is the typeface of the headings on the website and on the
public status page, and the app is built with it. Its files are the unchanged
subsets of Google Fonts.

The npm packages used by the web apps are listed with their licenses in
`package-lock.json`; they are installed at build time, not stored here.
