/**
 * How an installed copy gets to a newer release by hand, in both languages.
 *
 * The app says it in Settings and the website (apps/site) on its download
 * page. The website has no access to the app's dictionary, so the words live
 * here, as those of the agents do (agent-install.ts), and version.test.ts
 * compares the dictionary with them. What stands between backticks is code.
 */
export const UPGRADE_STEPS = {
  cs: 'Zazálohujte databázi, stáhněte nový ZIP a složky `status/` a `app/` nahrajte přes ty staré. Vaše nastavení v `config.php` v ZIPu není, takže zůstane. Vlastní úpravy v souborech `.htaccess` a `.user.ini` se přepíšou, uložte si je. Databázi si server při dalším spuštění upraví sám.',
  en: 'Back up the database, download the new ZIP and upload the folders `status/` and `app/` over the old ones. Your settings in `config.php` are not in the ZIP, so they stay. Your own changes in `.htaccess` and `.user.ini` are overwritten, so save them first. The server updates the database by itself the next time it runs.',
};
