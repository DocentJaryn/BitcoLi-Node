# BitcoLi

> ⚠️ Raná verze. Používejte jen částky, které si můžete dovolit ztratit.

Decentralizovaný Lightning „custodial" uzel pro malé skupiny lidí, kteří si důvěřují.

[English](README.md) | **Česky**

[![CI](https://github.com/DocentJaryn/BitcoLi-Node/actions/workflows/ci.yml/badge.svg)](https://github.com/DocentJaryn/BitcoLi-Node/actions/workflows/ci.yml)
[![Licence: AGPLv3](https://img.shields.io/badge/licence-AGPLv3-blue)](LICENSE)

---

## 🧠 Myšlenka

Současné regulace (např. Travel Rule, MiCA, DORA, ...) prakticky znemožňují provoz malých Lightning služeb.

Výsledkem je:
- centralizace
- větší problém při selhání jedné entity

BitcoLi jde opačným směrem:

👉 mnoho malých uzlů  
👉 více peněženek v jedné aplikaci - jedna je offline, platím/přijímám do jiné  
👉 malé zůstatky („pár piv")  
👉 důvěra mezi lidmi, které znám  

---

## ⚙️ Jak to funguje

- každý uživatel/uzel má svůj klíč (ed25519) odvozený ze seedu
- veřejný klíč slouží jako identifikátor
- klient své klíče derivuje pro každý uzel zvlášť => klient je na každém uzlu identifikován jiným klíčem
- každý uzel funguje jako samostatná peněženka s vlastní účetní knihou
- využívat uzel může pouze klient, který obdrží pozvánku (QR kód/connection string)
- klient provede handshake s uzlem, kde se vzájemně ověří totožnost a pomocí x25519 si vymění klíče (chacha20_poly1305) pro další komunikaci
- každá operace je kryptograficky podepsaná:
  - klient podepisuje požadavky na platbu
  - uzel podepisuje vydané faktury a jejich stav

👉 Nelze popřít:
- „tuhle platbu jsem neposlal"
- „tahle faktura neexistuje"

---

## 🚀 Instalace

**Klient (Android):** otevřený test na [Google Play](https://play.google.com/store/apps/details?id=com.bitcoli.client).

### Umbrel

1. V App Store otevřete **… → Community App Stores**.
2. Přidejte `https://github.com/DocentJaryn/UmbrelStore`.
3. Nainstalujte BitcoLi. LND, Tor i zálohy se nastaví samy.

### Docker Compose

Potřebujete Docker s Compose v2.20 nebo novějším a LND s dostupným REST API.

1. Na počítači s LND vytvořte macaroon, který umí jen to, co BitcoLi potřebuje. **Nepoužívejte `admin.macaroon`.**

   ```bash
   lncli bakemacaroon --save_to bitcoli.macaroon \
     uri:/lnrpc.Lightning/AddInvoice uri:/lnrpc.Lightning/ListInvoices \
     uri:/lnrpc.Lightning/SubscribeInvoices uri:/lnrpc.Lightning/DecodePayReq \
     uri:/lnrpc.Lightning/ListPayments \
     uri:/routerrpc.Router/SendPaymentV2 uri:/routerrpc.Router/TrackPaymentV2
   ```

2. Spusťte uzel:

   ```bash
   git clone https://github.com/DocentJaryn/BitcoLi-Node.git
   cd BitcoLi-Node
   ./install.sh --lnd-host 192.168.1.10:8080 --macaroon /cesta/bitcoli.macaroon
   ```

   LND na stejném počítači: `--lnd-host host.docker.internal:8080` (LND musí poslouchat i mimo localhost).
   LND v Umbrelu: přidejte `--umbrel` a zadejte jeho adresu v síti `umbrel_main_network`.

3. Otevřete <http://localhost:27608>, přihlaste se heslem, které instalace vypsala, a **zapište si seed**.
   Ze vzdáleného počítače použijte tunel: `ssh -L 27608:localhost:27608 uzivatel@server`.

| Port | Účel | Výchozí dostupnost |
|---|---|---|
| 27608 | administrace | jen localhost |
| 27609 | API pro klienty | celá síť; `BITCOLI_API_BIND=127.0.0.1` = jen přes Tor |

Všechna nastavení popisuje [.env.example](.env.example).

```bash
docker compose ps               # stav
docker compose logs -f          # logy
git pull && ./install.sh        # aktualizace (nejdřív si přečtěte CHANGELOG)
```

Data jsou v `data/` (klíče, seed, onion adresa, zálohy přátel) a `mysql_data/`. Oba adresáře i `.env` si zálohujte.

### Co uzel posílá na bitcoli.com

- **Heartbeat:** onion adresa a ID uzlu, přes Tor. Umožňuje připojení klientům bez Toru. Vypne ho `BITCOLI_HEARTBEAT=0`.
- **Výchozí záloha:** zašifrovaná záloha databáze. Vypnete ji odebráním serveru v administraci, sekce Backup.

---

## 👥 Skupiny a úrovně důvěry

Uživatelé jsou rozděleni do úrovní důvěry, např.:

- nízká důvěra (např. pokud pravidelně překračuje povolený zůstatek)
- nováček
- známý
- kamarád
- rodina

Každá úroveň má:
- max. zůstatek; fakturu, která by ho překročila, uzel nevystaví
- poplatky (plán, zatím bez poplatků)

---

## 🔄 Odolnost

- transakce se automaticky zálohují v šifrované podobě (chacha20_poly1305, klíč derivován ze seedu pro každý zálohovací uzel zvlášť) na vybrané ostatní BitcoLi uzly
- při pádu uzlu: po zadání seedu a alespoň jedné adresy spřáteleného BitcoLi uzlu se zálohou se obnoví poslední známý stav transakcí
- při ztrátě zálohy: klient předloží podepsané transakce jako důkaz, uzel ověří svůj podpis a bude je muset zařadit do historie (plán) — pokud tak neučiní, klientovi se zobrazí varování, že uzel podvádí
- při ztrátě seedu: závazky se řeší mimo systém (real-world)

---

## 🌐 Síť

- komunikace probíhá primárně přes Tor (.onion)
- podpora Toru v klientské app je zajištěna pomocí aplikace Orbot; v případě selhání se použije Tor proxy na serveru BitcoLi
- defaultně žádné port forwardingy
- žádná veřejná IP není potřeba, ale lze použít i clearnet na portu 27609

---

## 🔐 Proof of Consequences

Tento systém není založen na právních smlouvách ani regulaci, ale na reálných vztazích mezi lidmi.

> „Podvedeš mě? Poneseš následky."  
> Provozovatel uzlu nikdy nebude spravovat tolik, aby se mu vyplatilo utéct a vyměnit dlouhodobě budované vztahy za pár Satů.

---

## 🍺 Filosofie

👉 malé částky  
👉 známí lidé  
👉 žádná byrokracie  
👉 jednoduché nastavení  
👉 nezpochybnitelný zůstatek  
👉 jako zdroj pravdy se využívají podpisy transakcí  

---

## 🤝 Přispívání

Bugy a návrhy hlaste přes [GitHub Issues](../../issues), pull requesty jsou vítány – viz [CONTRIBUTING.md](CONTRIBUTING.md).
Bezpečnostní chyby hlaste soukromě podle [SECURITY.md](SECURITY.md).

Tento projekt spotřebovává spoustu času — podpořit jej můžete i zasláním finanční podpory přes Lightning Network na [donate@bitcoli.com](lightning:donate@bitcoli.com)

![Donate QR](https://bitcoli.com/lnd/qrdeposit/donate)

---

## ⚖️ Licence

Tento projekt je licencován pod [AGPLv3](LICENSE). Obsahuje knihovnu [PHP QR Code](https://phpqrcode.sourceforge.net/) (LGPLv3).

To znamená:
- můžeš ho používat a upravovat
- ale pokud ho provozuješ jako službu, musíš zveřejnit změny

---

## ⚠️ Disclaimer

Tento software není banka ani regulovaná služba.

Používáním tohoto software:
- svěřujete prostředky konkrétní osobě (provozovateli uzlu)
- důvěra je založena na reálném světě, osobních vztazích, ne na zákonech a regulacích

Autor neposkytuje finanční služby, nenese odpovědnost za ztrátu prostředků a dodává pouze software.

👉 Neukládejte více, než jste ochotni ztratit. Používejte na vlastní riziko.
