---
paths:
    - 'src/Security/**'
    - 'tests/Security/**'
    - 'tests/Controller/Security/**'
    - 'templates/security/**'
    - 'templates/components/Auth/**'
    - 'assets/js/modules/relogin.ts'
    - 'config/packages/security.yaml'
    - 'config/packages/webauthn.yaml'
---

# Security: voters and login

- **Voters** (`src/Security/Voter/`, `silarhi/voter-bundle`): one private method per rule, marked `#[Grants(self::EDIT)]`, whose `$subject` type tells what it votes on (none: a null subject only); no `supports()` nor `match`. The members' voters extend `AbstractMemberVoter`, which denies a visitor and hands the rules the `User`; `EventVoter` reads the token itself, a published event being public. PHPStan's dead-code detector and Rector's dead-code set know about these methods (`phpstan.dist.neon`, `rector.php`)
- **Login return** (`src/Security/LoginTargetPath.php`): a "log in to…" link passes `?_target_path=` (a local path, optionally with a fragment) to the login, sign-up or social login, which keep it in the firewall's target-path session entry and lead back to it. `#participer` makes the event page record the "J'y vais" clicked before the login (`assets/js/listeners/like.ts`)
- **Login gone during a script's request** (`src/Security/LoginNeededListener.php`): a request sent with `X-Requested-With` that the firewall would send to the login (a visitor, a member logged in by the remember-me cookie only where the full login is needed: an expired session, a logout in another tab) answers a 401 `X-Login-Needed` `{"loginNeeded": true}` instead of the redirect, which `fetch()` would follow to the login page's HTML. `assets/js/utils/http.ts` tells the page (`app:login-needed`) and `assets/js/modules/relogin.ts` offers once to log in again in a new tab, leading back to the page with `?fromRelogin` (`_target_path`), which tells the page that opened it and closes: the page and what was typed in it stay
- **Login by passkey** (`src/Security/Passkey/`): a passkey verified on the device logs in without the password nor a second factor, through the `webauthn` authenticator of the main firewall (`/login/passkey/options`, `/login/passkey`; its `WebauthnToken` is not one of scheb's `security_tokens`), and is remembered as the login form is (`PasskeyRememberMeListener` turns on the remember-me badge: `passkeyLogin()` posts no `_remember_me`), on `PasskeyCredentialRepository` / `PasskeyUserEntityRepository` over `WebauthnKey`. The login page offers the passkeys in the autofill of its e-mail field and a button (`<twig:Auth:PasskeyLogin>`, `passkeyLogin()` of `@silarhi/app-js`). New passkeys are discoverable (`PasskeyCreationOptionsFactory`), registered under `User::$webauthnUserHandle` (16 random bytes in hex; the members whose passkeys predate it keep their id until their last passkey is gone). The passkeys stay the second factor of jbtronics/2fa-webauthn
