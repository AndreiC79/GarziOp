# MCP / OAuth - V7.14.0 laborator

Endpoint: `PUBLIC_URL/mcp.php`, transport Streamable HTTP (raspunsuri JSON).
Autentificare OAuth authorization code + PKCE S256, inregistrare dinamica client.
Metadate: `PUBLIC_URL/mcp-oauth.php?action=resource` si
`PUBLIC_URL/.well-known/oauth-authorization-server`.

In config/config.php, adaugati la array-ul principal:

```php
'mcp' => ['public_url' => 'https://ADRESA-SITE/DIRECTOR-PUBLIC'],
```

Adresa trebuie sa corespunda exact directorului public accesibil extern. Pe localhost
se determina automat. Pe server trebuie HTTPS si mod_rewrite activ. Pentru instalare
intr-un subdirector, publicati si metadatele RFC8414 de la radacina domeniului:
`/.well-known/oauth-authorization-server/DIRECTOR-PUBLIC`, rutate catre endpointul
metadata de mai sus. Clientii pot utiliza si alternativa din directorul public.

Din Administrare > Personal si acces > Cont si drepturi, activati accesul MCP numai pentru utilizatorii doriti:
read / schedule / full. Drepturile curente ale contului se intersecteaza la fiecare
apel cu nivelul API si acordul OAuth. Conturile inactive, API=none si conturile care
trebuie sa schimbe parola temporara nu pot autoriza o conexiune.

Configurati aplicatia AI cu URL-ul MCP si OAuth. Introduceti parola numai pe pagina
platformei. Verificati numele aplicatiei si domeniul callback afisate, apoi aprobati.
Tokenul access expira intr-o ora; refresh se roteste, expira dupa 30 zile de inactivitate.
Revocarea tokenului MCP curent din administrare opreste si reinnoirea lui.
Dezactivarea nivelului MCP opreste toate conexiunile utilizatorului.

Nu se modifica schema SQL. Tokenurile sunt in tabela existenta api_tokens, iar
codurile temporare si refresh sunt hash-uite in storage/security/mcp-oauth.json.
Acest director trebuie sa fie inaccesibil HTTP si scriibil de PHP. Nu il publicati
in Git sau in pachetele FTP. Pastrati-l la update.

Instrumente: context, guards, schedule, best_guard_days, add_booking (OG),
move_operation, delete_operation. Operatiile folosesc fluxul existent, inclusiv
aprobarea EXTRA, limitele de rol, stagiile si jurnalul.
Schimbarea garzilor prin MCP nu este inclusa in acest prim set de instrumente.

Testarea locala acopera protocolul si autentificarea. ChatGPT accepta in prezent
conectarea serverelor MCP personalizate numai pe web, nu in aplicatia mobila.
Este necesar un server HTTPS accesibil clientului AI; localhost de pe PC nu este
accesibil serviciilor ChatGPT/Claude. Validarea cu clientii reali se face dupa
deploy. Disponibilitatea si configurarea conectorului depind de contul AI utilizat.

Pachetul FTP nu include config/config.php sau fisierele JSON de autentificare.
