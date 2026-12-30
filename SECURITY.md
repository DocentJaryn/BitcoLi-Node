# Security policy

BitcoLi Node holds other people's money. Please report vulnerabilities privately.

## Reporting

Use **Security → Report a vulnerability** in this repository
([private vulnerability reporting](https://docs.github.com/en/code-security/security-advisories/guidance-on-reporting-and-writing-information-about-vulnerabilities/privately-reporting-a-security-vulnerability)).
Do not open a public issue. Write in English or Czech and include the version, the impact and steps to reproduce.

## Supported versions

Only the latest release gets security fixes.

## Known limitations

- Users trust the node operator. Signatures prove what happened, they do not protect the funds.
- The seed and keys are stored unencrypted in `data/keys`. Anyone with access to that directory controls the node identity.
- The LND certificate is not verified unless `LND_TLS_CERT` is set. Reach LND only over a network you trust.
- The admin UI uses plain HTTP. Do not expose port 27608; use an SSH tunnel or a reverse proxy with TLS.
