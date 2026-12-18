# Demo and CI

## Demo and CI

`ci/` builds a real Evolution CMS with this plugin (see [`ci/README.md`](../ci/README.md)). With Docker:

```sh
ci/demo.sh                                          # CMS on http://localhost:8081, seeded, simulated Cloudflare
docker compose -f ci/compose.yaml run --rm test     # unit suite inside a real CMS build
docker compose -f ci/compose.yaml run --rm build    # installed zip + smoke test
```

`php artisan cloudflare:demo --seed` turns a **throwaway** site into the demo: it switches the API to the in-process
simulator (`api.fake_api`), saves a dummy token, maps the simulator's zone, pins `purge.site_url`, turns the real-IP
override on and writes sample purges, IP rules and suggestions. It refuses a site with a real token unless `--force`.
To see how the page asks for a missing permission, set `api.fake_permissions` in the site override to a list of
`FakeCloudflare::ALL_PERMISSIONS` names without the ones to refuse, then press *Check the token now*.
