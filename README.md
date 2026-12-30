# BitcoLi

**English** | [Česky](README.cs.md)

[![CI](https://github.com/DocentJaryn/BitcoLi-Node/actions/workflows/ci.yml/badge.svg)](https://github.com/DocentJaryn/BitcoLi-Node/actions/workflows/ci.yml)
[![License: AGPLv3](https://img.shields.io/badge/license-AGPLv3-blue)](LICENSE)

> ⚠️ Early version. Use only amounts you can afford to lose.

A decentralized custodial Lightning node for small groups of people who trust each other.

Regulation (Travel Rule, MiCA, DORA, …) makes small Lightning services hard to run, which leads to centralization.
BitcoLi goes the other way: many small nodes, small balances ("a few beers"), and trust between people who know each other.
One app holds several wallets, so when one node is offline you pay from another.

## How it works

- Every user and node has an ed25519 key derived from a seed. The client uses a different key for each node.
- A node is a separate wallet with its own ledger. Only invited clients can use it (QR code or connection string).
- The client and the node verify each other and agree on session keys (x25519, ChaCha20-Poly1305).
- The client signs every payment request, the node signs every invoice and its state. Neither side can deny a transaction.
- Users are divided into trust levels. The node does not issue an invoice that would exceed the balance limit of the level.
- Transactions are backed up, encrypted, to other BitcoLi nodes you choose. The seed and the address of one of them restore the ledger as of the last backup.

## Installation

**Client (Android):** open testing on [Google Play](https://play.google.com/store/apps/details?id=com.bitcoli.client).

### Umbrel

1. In the App Store open **… → Community App Stores**.
2. Add `https://github.com/DocentJaryn/UmbrelStore`.
3. Install BitcoLi. LND, Tor and backups are configured automatically.

### Docker Compose

You need Docker with Compose v2.20 or newer and LND with a reachable REST API.

1. On the LND machine create a macaroon limited to what BitcoLi needs. **Do not use `admin.macaroon`.**

   ```bash
   lncli bakemacaroon --save_to bitcoli.macaroon \
     uri:/lnrpc.Lightning/AddInvoice uri:/lnrpc.Lightning/ListInvoices \
     uri:/lnrpc.Lightning/SubscribeInvoices uri:/lnrpc.Lightning/DecodePayReq \
     uri:/lnrpc.Lightning/ListPayments \
     uri:/routerrpc.Router/SendPaymentV2 uri:/routerrpc.Router/TrackPaymentV2
   ```

2. Start the node:

   ```bash
   git clone https://github.com/DocentJaryn/BitcoLi-Node.git
   cd BitcoLi-Node
   ./install.sh --lnd-host 192.168.1.10:8080 --macaroon /path/to/bitcoli.macaroon
   ```

   LND on the same machine: `--lnd-host host.docker.internal:8080` (LND must not listen on localhost only).
   LND in Umbrel: add `--umbrel` and use its address in the `umbrel_main_network` network.

3. Open <http://localhost:27608>, sign in with the password printed by the installer and **write down the seed**.
   From another computer use a tunnel: `ssh -L 27608:localhost:27608 user@server`.

| Port | Purpose | Reachable by default from |
|---|---|---|
| 27608 | admin UI | localhost only |
| 27609 | client API | the whole network; `BITCOLI_API_BIND=127.0.0.1` = Tor only |

All settings are described in [.env.example](.env.example).

```bash
docker compose ps               # status
docker compose logs -f          # logs
git pull && ./install.sh        # upgrade (read the CHANGELOG first)
```

Data is stored in `data/` (keys, seed, onion address, friends' backups) and `mysql_data/`. Back up both directories and `.env`.

### What the node sends to bitcoli.com

- **Heartbeat:** the onion address and node ID, over Tor. It lets clients without Tor connect. Turn it off with `BITCOLI_HEARTBEAT=0`.
- **Default backup:** the encrypted database backup. Turn it off by removing the server in the admin UI, section Backup.

## Contributing

Report bugs and ideas in [GitHub Issues](../../issues); see [CONTRIBUTING.md](CONTRIBUTING.md) for pull requests.
Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

Donations over Lightning: [donate@bitcoli.com](lightning:donate@bitcoli.com)

## License

[AGPLv3](LICENSE): you may use and modify BitcoLi, but if you run it as a service, you must publish your changes.
Includes [PHP QR Code](https://phpqrcode.sourceforge.net/) (LGPLv3).

## Disclaimer

This software is neither a bank nor a regulated service. You entrust funds to a specific person, the node operator.
The author provides software only and is not liable for lost funds. Use at your own risk.
