# Email — stato del progetto

Ultimo aggiornamento: 2026-09-26

## Cosa esiste oggi

### 1. Email automatiche sul cambio stato ordine
Quando lo stato di un ordine cambia (Nuovo → In lavorazione → Evaso / Annullato) dal
pannello admin, il cliente riceve automaticamente una email di aggiornamento.

- Mailable: [`backend/app/Mail/OrderStatusUpdated.php`](../backend/app/Mail/OrderStatusUpdated.php)
- Vista: [`backend/resources/views/emails/order-status.blade.php`](../backend/resources/views/emails/order-status.blade.php)
- Trigger: [`backend/app/Observers/OrderObserver.php`](../backend/app/Observers/OrderObserver.php),
  registrato in `AppServiceProvider::boot()`
- Parte solo se l'ordine ha un `customer_email` e lo stato è effettivamente cambiato.

### 2. Comunicazioni broadcast (offerte/novità)
> **Aggiornato il 2026-09-28**: ora ci sono due tipi, *promozionale* (solo a chi ha
> dato il consenso marketing, con link di disiscrizione) e *di servizio* (a tutti,
> solo avvisi su account e ordini). Dettagli e regole in [PRIVACY.md](PRIVACY.md).

> **Aggiornato il 2026-10-07**: per le comunicazioni *di servizio* c'è l'opzione "A chi
> inviarla": **Tutti i clienti** oppure **Solo i clienti che scelgo io** (selezione
> multipla con ricerca per nome, username o email, solo clienti registrati, staff
> escluso). Serve per avvisi mirati (es. un problema con un ordine). La selezione
> manuale **non esiste per le promozionali**, che restano limitate a chi ha dato il
> consenso (`Communication::recipients($type, $userIds)` la ignora). Lo storico mostra
> la colonna "Inviata a" (`communications.audience`: `all` / `selected`). Test in
> `backend/tests/Feature/MarketingConsentTest.php`.

Nuova voce di menu **Comunicazioni** nel pannello admin (`/admin/communications`).
Permette di scrivere un oggetto + testo (editor ricco) e inviarlo via email a tutti i
clienti: sia quelli registrati sia i clienti "guest" che hanno lasciato una email su un
ordine. L'invio parte subito dopo il salvataggio e resta uno storico consultabile
(oggetto, numero destinatari, chi l'ha inviata, quando).

- Modello: [`backend/app/Models/Communication.php`](../backend/app/Models/Communication.php)
  — il metodo `recipientEmails()` calcola la lista destinatari (deduplicata)
- Mailable: [`backend/app/Mail/BroadcastCommunication.php`](../backend/app/Mail/BroadcastCommunication.php)
- Resource Filament: [`backend/app/Filament/Resources/Communications/`](../backend/app/Filament/Resources/Communications/)
- Ogni destinatario riceve una email singola (nessun indirizzo email è visibile agli
  altri destinatari).

> **Dal 2026-09-28** passano dalla coda anche l'email di **verifica** e quella di
> **reimposta password** (`AppNotificationsQueuedVerifyEmail` e
> `QueuedResetPassword`, usate da `User::sendEmailVerificationNotification()` e
> `sendPasswordResetNotification()`). Prima partivano subito: se il server email non
> rispondeva, la registrazione andava in errore anche se l'account era già stato
> creato. Ora la registrazione riesce sempre e l'email viene inviata (con 3
> tentativi a distanza di un minuto) appena il worker è attivo. **Senza queue worker
> in produzione nessuna email parte**, nemmeno quella di verifica.

> **Email di cambio stato e coda (corretto il 2026-09-29)**: la coda salva solo un
> riferimento all'ordine e lo rilegge dal database quando l'email parte. Prima, se
> lo stato cambiava di nuovo prima dell'invio (es. worker spento, o "In lavorazione"
> e subito "Evaso"), tutte le email mostravano l'ultimo stato. Ora
> `OrderStatusUpdated` salva stato, corriere, numero e link di tracking nel momento
> del cambio. Test: `tests/Feature/OrderStatusEmailTest.php`. Nota per lo sviluppo:
> un `queue:work` sempre acceso tiene in memoria il codice vecchio, dopo una modifica
> va riavviato (`php artisan queue:restart`).

Entrambe le mailable implementano `ShouldQueue`: gli invii non bloccano il pannello,
finiscono in coda (tabella `jobs`) e vengono spediti dal **queue worker** (vedi sotto).

### 3. Email all'admin per ogni nuovo ordine (sessione del 2026-09-27)
A ogni ordine dal sito parte `App\Mail\NewOrderForAdmin` verso l'indirizzo in
`ADMIN_ORDER_EMAIL` (`.env`, oggi `Flbeauty32@gmail.com`): cliente, telefono,
indirizzo di spedizione, prodotti con quantità e prezzi, sconto, spedizione,
totale e pulsante "Apri l'ordine nel pannello". Il "Rispondi" dell'email va
direttamente al cliente. Se la variabile è vuota l'email non parte.

Riepilogo ordine condiviso tra email al cliente e all'admin:
`resources/views/emails/partials/order-summary.blade.php`.

L'email di cambio stato ora dice "In attesa di pagamento" per gli ordini nuovi e,
quando l'ordine è evaso con un numero di tracking, mostra corriere, numero e
"Segui la spedizione". Parte anche se il tracking viene inserito dopo aver già
messo l'ordine in "Evaso" (`OrderObserver`).

### 4. Email di benvenuto con il codice sconto (2026-10-14)
> **Dal 2026-12-11 parte solo se il codice di benvenuto è attivo** (pannello: Sconti → Codici di benvenuto →
> Impostazioni, dove si cambiano anche percentuale e giorni; i giorni scritti nell'email sono quelli del codice).
> **Oggi è spento**: nessuna email di benvenuto. Dettagli in [FRONTEND.md](FRONTEND.md), sezione «Codice di benvenuto».

Quando un cliente **verifica l'email** (link nell'email o pulsante dell'admin) parte `App\Mail\WelcomeDiscountMail`
(vista `emails/welcome-discount.blade.php`) con il suo **codice personale** `BENVENUTO-XXXXXX`: 15% sul totale dei
prodotti, valido 30 giorni dall'invio, una sola volta, solo con il suo account. La ricevono **tutti** i nuovi clienti
(non lo staff) e una volta sola, anche senza il consenso alle offerte (vedi [PRIVACY.md](PRIVACY.md)). Il codice si
mostra solo nell'email, non nell'account. Se l'invio fallisce la verifica va a buon fine lo stesso: il codice esiste e
nella scheda admin «Codici di benvenuto» compare «Non inviata». Percentuale e giorni: `config/shop.php`. Dettagli del
funzionamento in [FRONTEND.md](FRONTEND.md) (sezione «Codice di benvenuto»). I clienti già registrati prima del
2026-10-14 **non** lo ricevono.

### 5. Ordini modificati o annullati e campanella (2026-10-16)
Nuove email: `OrderUpdatedMail` (al cliente: «Hai modificato l'ordine…» oppure «Il tuo ordine è stato aggiornato», col riepilogo e l'elenco di cosa è cambiato) e `OrderChangedForAdmin` (all'admin: ordine modificato o annullato dal cliente). **Ogni email ai clienti registrati ha anche una notifica nel sito** (campanella, 60 giorni), tranne verifica email e reset password. Dettagli in [FRONTEND.md](FRONTEND.md), sezione «Campanella, modifica e annullamento ordini».

## Come si testa in locale (nessun account esterno, nessun dominio)

Le email non vengono davvero spedite su internet: vengono catturate da **Mailpit**, un
finto server SMTP che gira sul PC e mostra le email ricevute in una webmail locale.

**Modo più semplice**: `tools/start-dev.bat` (doppio click) avvia tutto insieme —
backend, sito React, Mailpit e worker delle code — e apre nel browser il sito e la
casella di Mailpit. Le email arrivano **solo su Mailpit** finché nel `.env` c'è
`MAIL_HOST=127.0.0.1` / `MAIL_PORT=1025`: per riceverle davvero serve un SMTP reale
(Brevo, vedi sotto).

In alternativa, solo la parte email:

1. Avvia `tools/start-dev-mail.bat` (doppio click) — apre due finestre:
   - **Mailpit**: cattura le email, interfaccia su http://127.0.0.1:8025
   - **Queue worker** (`php artisan queue:work`): spedisce davvero le email in coda
     verso Mailpit
2. Lascia il backend Laravel avviato come al solito (`php artisan serve`)
3. Fai un cambio di stato ordine o invia una comunicazione dal pannello admin
4. Apri http://127.0.0.1:8025 per vedere le email arrivate, con anteprima HTML

Configurazione già impostata in `backend/.env`:
```
MAIL_MAILER=smtp
MAIL_HOST=127.0.0.1
MAIL_PORT=1025
MAIL_FROM_ADDRESS="no-reply@flbeauty.it"
```

Se chiudi le finestre di Mailpit/queue worker, le email restano "in coda" finché non
rilanci il worker — non vengono perse, semplicemente non partono finché nessuno le
processa.

## Percorso verso la produzione (quando ci sarà il dominio flbeauty.it)

Piano deciso con l'utente:

1. **Aruba** (o altro registrar): acquisto del dominio `flbeauty.it`. Da lì si possono
   anche attivare caselle email "vere" da leggere (es. info@flbeauty.it), se servono.
2. **Brevo**: provider scelto per l'invio automatico delle email applicative (conferme
   ordine, cambio stato, comunicazioni broadcast) — gestisce sia invii transazionali
   sia campagne marketing, piano gratuito disponibile, adatto al caso d'uso.
3. Collegamento: si crea un account Brevo, si verifica il dominio flbeauty.it
   aggiungendo i record DNS richiesti (SPF/DKIM) nel pannello Aruba.
4. Passaggio in produzione: basta aggiornare le variabili `MAIL_*` nel `.env` di
   produzione (mailer `smtp` o driver dedicato Brevo, host/credenziali forniti da
   Brevo) — il codice applicativo non cambia.

Nota: Brevo NON sostituisce una casella di posta leggibile (tipo Gmail/Outlook) — serve
solo a spedire. Le caselle "vere" restano su Aruba o Google Workspace/Zoho, se servono.

## Possibili estensioni future (non ancora fatte)
- Segmentazione automatica destinatari nelle Comunicazioni (es. solo chi ha ordinato di
  recente; la scelta manuale dei clienti c'è già per quelle di servizio)
- Tracking apertura/click sulle comunicazioni broadcast
- Template email multipli riutilizzabili invece del singolo editor libero

## Quando partono le email in produzione (2026-10-08)
- **Email singole** (verifica account, conferma ordine, cambio stato, reset password): partono
  **subito dopo la risposta al cliente** (`QUEUE_CONNECTION=deferred` nel `.env` di produzione).
  Non servono il cron né un worker. Se l'invio fallisce non viene riprovato: l'errore resta in
  `storage/logs` (volumi piccoli, accettato)
- **Comunicazioni dall'admin**: fino a **30 destinatari** partono subito; oltre, passano dalla coda
  `database` e le spedisce il cron di Aruba (`backend/cron.php`, ogni 10 minuti) a gruppi
  (`CreateCommunication::IMMEDIATE_LIMIT`)
- In sviluppo resta `QUEUE_CONNECTION=database` con `queue:work` e Mailpit, come prima

## SMTP di Aruba in produzione (2026-10-08)
Si parte con la casella `info@flbeauty.it` (Brevo resta per più avanti, per le comunicazioni di
massa): `MAIL_HOST=smtps.aruba.it`, `MAIL_PORT=465`, `MAIL_SCHEME=smtps`,
`MAIL_USERNAME=info@flbeauty.it`, password della casella. Valori standard Aruba, da verificare
nella loro guida. Il mittente è **`info@flbeauty.it`** (non `no-reply@`): l'SMTP di Aruba di
norma accetta solo il mittente della casella autenticata, e così i clienti rispondono a `info@`.
La password si scrive nel `.env` del server con `read -s` (non nella chat né in git); finché
`MAIL_MAILER=log` le email non partono ma finiscono in `storage/logs`.

### Lezioni dalla messa online (2026-10-08)
- **Dopo ogni modifica a mano del `.env` sul server** (File Manager, `nano`) va lanciato
  `php artisan config:cache`: Laravel tiene una copia veloce della configurazione e continua a usare
  i valori vecchi (così per qualche minuto il sito mandava con la password precedente). Il comando
  con `read -s` di DEPLOY.md lo fa già da solo
- **Aruba blocca l'invio da una casella nuova** (errore `525 … Invio disabilitato per la casella,
  modificare la password`) finché non se ne cambia la password dal pannello; dopo il cambio
  l'attivazione può impiegare qualche minuto (`535` autenticazione fallita nel frattempo)
- **Dalla riga di comando SSH le porte SMTP risultano chiuse**, ma dal sito (web) l'invio funziona:
  per provare la posta si usa il sito vero (es. una registrazione di prova), non `artisan tinker`
- Gli errori di invio compaiono nel registro con qualche secondo di ritardo: le email singole
  partono dopo la risposta al cliente (`deferred`)
- Prova superata: la mail di verifica arriva a Hotmail da `info@flbeauty.it`

## Grafica delle email (2026-10-08)
Tutte le email del sito usano **lo stesso layout** (`backend/resources/views/components/mail/layout.blade.php`)
nei colori del sito: sfondo rosa cipria, logo, titoli in serif (Georgia), pulsante pieno rose-gold,
piè di pagina con WhatsApp, email e TikTok (`backend/config/brand.php`, da tenere uguale a
`frontend/src/config/contacts.js`). Tutto in italiano, con formule neutre. Componenti:
`x-mail.layout`, `x-mail.heading`, `x-mail.button`, `x-mail.status`.

| Email | Vista | Quando |
|---|---|---|
| Verifica account | `emails/action` (da `AppServiceProvider`) | registrazione |
| Reset password | `emails/action` (da `AppServiceProvider`) | "password dimenticata" |
| Conferma ordine | `emails/order-confirmation` | ordine dal sito o dall'admin |
| Cambio stato / tracking | `emails/order-status` | stato dell'ordine cambia |
| Nuovo ordine (per l'admin) | `emails/new-order-admin` | ordine dal sito |
| Comunicazioni | `emails/broadcast` | invio dall'admin |

Note: il logo è `public/images/email-logo.png` (144 px, 32 KB: le email non mostrano bene il WebP e il
logo grande pesa troppo). Nella conferma d'ordine in attesa di pagamento c'è il riquadro "Cosa succede
adesso" (prodotti riservati → istruzioni su WhatsApp → ordine confermato al pagamento), lo stesso
messaggio della finestra di conferma del checkout. Il mittente è `F&L Beauty <info@flbeauty.it>`
(`MAIL_FROM_NAME="F&L Beauty"`). Le email di verifica/reset hanno anche la versione solo testo
(`emails/action-text`). Per un'anteprima grafica: generare l'HTML dalle viste con dati d'esempio e
aprirlo nel browser (o inviare una prova a Mailpit in locale).

## Monitoraggio delle email e mittenti (2026-10-08)
**Registro delle email** (nei log di Laravel, non nel pannello admin): ogni email che il sito prova a
inviare viene scritta in `backend/storage/logs/mail-AAAA-MM-GG.log` (canale `mail` in `config/logging.php`,
conservato 14 giorni come gli altri log). Una riga per email, con tipo, destinatario, oggetto e, se fallisce,
il motivo (es. `525 Invio disabilitato`, `535 password`). Codice: `App\Listeners\LogMailEvents` (eventi
`MessageSent` e `JobFailed`). Per leggerlo, via SSH nella cartella `home`:
```bash
tail -n 30 backend/storage/logs/mail-$(date +%F).log      # le ultime email di oggi
grep ERRORE backend/storage/logs/mail-*.log               # solo i fallimenti
```
Se un invio fallisce **non si ripete da solo** (coda `deferred`): si vede nel log e si può rimandare a mano.
- **Limite onesto:** `INVIATA` vuol dire che il server di posta (Aruba) ha accettato il messaggio. Se poi
  finisce nello spam o viene scartato da Hotmail/Gmail **da qui non si vede**. Per quello servono le
  statistiche di un servizio come Brevo/Mailjet (passaggio previsto quando ci saranno molti clienti)
- **Email in spam (Outlook, Hotmail, iCloud) — 2026-10-11:** il DNS è già a posto (verificato: SPF `include:_spf.aruba.it`,
  DKIM `a1._domainkey`, DMARC `p=none`). Il problema è la reputazione di un dominio nuovo con pochi invii; migliora col
  tempo e con le segnalazioni «non è spam». Per questo la schermata dopo la registrazione e il messaggio del login
  invitano a controllare la posta indesiderata e ad aggiungere `info@flbeauty.it` ai contatti. Se resta un problema
  serio: Brevo (vedi sopra) o portare DMARC a `p=quarantine` solo dopo settimane di invii puliti.
- Gli indirizzi nel log sono dati personali: stanno solo sul server, 14 giorni (come gli altri log)
- Una versione con tabella nel database e pagina nel pannello esisteva per poche ore (2026-10-08): è stata
  tolta per scelta (migration `drop_email_logs_table`)

**Mittenti:**
| Email | Da | Rispondendo scrivi a |
|---|---|---|
| Ordini (conferma, cambio stato, avviso per te) | `info@flbeauty.it` | `info@` |
| Verifica account, reset password, comunicazioni | `no-reply@flbeauty.it` | `info@` (impostato come "Rispondi a") |

`no-reply@` **non è una casella da leggere**: è un **alias** di `info@`, da creare in Aruba (Webmail →
Impostazioni dominio → *Alias*). Finché l'alias non esiste e `MAIL_NOREPLY_ADDRESS` non è nel `.env`, tutte
le email partono da `info@` (così Aruba non rifiuta nulla). Per attivarlo: creare l'alias, poi nel `.env`
del server `MAIL_NOREPLY_ADDRESS="no-reply@flbeauty.it"` e `php artisan config:cache`, e controllare nel
log delle email (`mail-*.log`) che le prossime risultino `INVIATA`.
Indirizzo di contatto pubblico (sito, privacy, avviso nuovi ordini `ADMIN_ORDER_EMAIL`): **`info@flbeauty.it`**.

### Esito della prova con l'alias no-reply (2026-10-08): NON funziona su Aruba
Aruba **rifiuta l'invio a nome di un alias**: `550 5.1.0 <no-reply@flbeauty.it> … Mittente non consentito`.
L'alias serve solo a *ricevere* (inoltra a `info@`). Il registro delle email (log) ha segnalato subito l'errore.
Quindi **oggi tutte le email partono da `info@flbeauty.it`** (con "Rispondi a" sempre `info@`) e il codice è
già pronto per cambiare: basta valorizzare `MAIL_NOREPLY_ADDRESS` nel `.env` (ora commentato). Strade per
avere davvero un `no-reply@`:
1. una **vera casella** `no-reply@flbeauty.it` in Aruba (le caselle sono 5 nel piano) **più** un secondo
   accesso SMTP con le sue credenziali per le email automatiche (richiede una modifica al codice: un
   secondo mailer). Utile solo se il nome del mittente conta davvero
2. un servizio come Brevo/Mailjet, dove si può scegliere il mittente (previsto in futuro)
Consiglio: restare su `info@` per ora, è anche più accogliente per i clienti ("rispondi a questa email").
Attenzione quando si modifica il `.env` a mano: l'ultima riga deve finire con un "a capo", altrimenti
la riga aggiunta si attacca alla precedente e il sito dà errore 500 (successo il 2026-10-08, ripristinato).
