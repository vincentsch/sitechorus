# UnSpar's API contract, pinned

`openapi.json` is UnSpar's public OpenAPI document (`docs/openapi/unspar-api-v1.yaml`
in the UnSpar repository), converted from YAML to JSON because PHP cannot read
YAML without an extension. The tests validate every answer of the fake UnSpar
(`tests/Support/FakeUnSpar.php`) against its schemas with the Opis validator,
so the fake cannot drift from the real API unnoticed. It is a test fixture and
never part of the plugin package.

- Source: the UnSpar repository's `sitechorus-connector` branch, commit
  `92f3cbdd4` (the file last changed in `bb0243613e07e88afa906d60d9bb1960fdd8d566`
  on 2026-11-13: the free start's `state`, `team.personal` and the
  credits' expiry in `whoami`).
- SHA-256 of the YAML file: `de9bdd041a7032dd200b0c6928ae805815fc0dce63dc6363e2b544a415b1ca15`.

Convert it again after UnSpar changes its contract, from the repository root:

```sh
python3 -I -c 'import json,sys,yaml; json.dump(yaml.safe_load(open(sys.argv[1])), open(sys.argv[2],"w"), indent=1, ensure_ascii=False, default=str); open(sys.argv[2],"a").write("\n")' \
	/path/to/unspar/docs/openapi/unspar-api-v1.yaml tests/fixtures/unspar/openapi.json
```

and update the commit and hash above. The OAuth endpoints (metadata,
registration, token) are not in this document; the fake follows UnSpar's
controllers for them (`HostedMcpMetadataController`,
`ConnectorClientRegistrar`, Laravel Passport's token endpoint).
