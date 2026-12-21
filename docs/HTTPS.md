# HTTPS in production

The production stack (`docker-compose.prod.yml`) puts **Caddy** (service
`proxy`) in front of everything. Caddy terminates TLS, gets the certificate
from Let's Encrypt and renews it by itself.

```
browser ──https──▶ proxy (Caddy, 80/443) ──▶ web (nginx: React app, /api) ──▶ backend (Laravel)
```

Only ports 80 and 443 are open; the database, backend, AI service and Ollama
stay internal. Port 8080 is no longer published: use https.

## With a real domain

1. Point the domain's DNS (an `A` record, e.g. `erp.example.tn`) to the server's public IP.
2. Open ports 80 and 443 on the server and its firewall. Let's Encrypt checks the domain over port 80.
3. In `.env`:

   ```
   ERP_DOMAIN=erp.example.tn
   APP_URL=https://erp.example.tn
   FRONTEND_URL=https://erp.example.tn
   ```

4. Start: `docker compose -f docker-compose.prod.yml -p erp-prod up -d --build`

The first request may take a few seconds while the certificate is issued.
HTTP is redirected to HTTPS, and browsers are told to use HTTPS for a year (HSTS).

Certificates live in the `caddy_data` volume. Keep it: deleting it means new
certificates, and Let's Encrypt limits how many it issues per week.

## On one machine (no domain)

Leave `ERP_DOMAIN` empty: Caddy serves `https://localhost` with a certificate
it signs itself. Browsers warn about it; that is expected. No HSTS is sent for
localhost, so the dev frontend on `http://localhost:5173` keeps working.

## Behind it

- nginx passes the original scheme (`X-Forwarded-Proto: https`) to Laravel, so
  links Laravel builds use https.
- Laravel trusts only the scheme and port from the proxies, not the client
  address. A client-supplied `X-Forwarded-For` would otherwise let anyone dodge
  the login lockout, which is counted per address.

## Checked

On throwaway containers (Caddy → the production nginx config → the dev backend):
the Caddyfile validates for `localhost` and for a real domain, `http://` answers
`308` to `https://`, the page and `/api` are served over TLS, and the nginx
config passes `nginx -t`. A real Let's Encrypt certificate can only be tested
on a server with a public domain.
