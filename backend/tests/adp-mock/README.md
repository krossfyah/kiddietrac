# Mock ADP (test only)

Local stand-in for the ADP API Central endpoints the ADP connection uses (ADP phase B, 2026-12-04). KiddieTrac
has no ADP sandbox yet, so the connection is tested against this server. It is built from ADP's published sample
payloads. See the header of `mock_adp.py` for which parts come from ADP's documentation and which are assumptions.

- It listens on 127.0.0.1 only and requires mutual TLS with its own throwaway test CA.
- Only a **test agency** can point at it, through `agency_adp_api.test_base`. `HrAdpApi::hosts` refuses it for any
  other agency, and a test agency without it never reaches ADP.
- `e2e.php` runs the whole flow on agency 6 inside one transaction that is rolled back. The flow covers the
  certificate request (CSR), the certificate, the tests, workers and matching, the checks, sending, retries, an
  unknown outcome, resending rejected rows, the director view, a dry automatic send and dry certificate warnings,
  and disconnecting. It deletes its files afterwards. Nothing is e-mailed, because test agencies send nothing.

```sh
RUN=/home/master/adp-mock-run; B=~/applications/prxgmnggjv/public_html/kiddietrac/backend
sh $B/tests/adp-mock/setup.sh $RUN $B && cp $B/tests/adp-mock/sign.sh $RUN/
echo '{"client_id":"x","client_secret":"y","company_codes":[],"earning_codes":[],"coded_codes":[],"workers":[]}' > $RUN/config.json
(cd $RUN && setsid nohup python3 $B/tests/adp-mock/mock_adp.py $RUN 18443 > mock.log 2>&1 < /dev/null &)
cd $B && php8.3 tests/adp-mock/e2e.php $PWD $RUN 18443      # ~2 minutes (one deliberate 45 s timeout)
pkill -f mock_adp.py; rm -rf $RUN storage/app/adp-mock      # clean up afterwards
```
