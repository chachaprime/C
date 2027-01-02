# LianLian Global key files

Place only the merchant's locally generated PKCS#8 RSA private key and the official LianLian Global response-verification public key here:

- `lianlian-private-pkcs8.pem`
- `lianlian-global-public.pem`

This directory is mounted read-only into the app container at `/run/secrets` and is excluded from Git. Never commit keys, paste them into chat, or place them in frontend code. Confirm the exact public-key rotation and key-exchange procedure with LianLian before production.
