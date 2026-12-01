# Deposit-only test on BSC testnet

This procedure uses valueless test tokens on chain **97**. It does not configure
a signer or enable withdrawals, investments, referrals or mainnet operations.
No private keys, seed phrases, old database migrations or seed files are needed.

## 1. Prepare two test wallets

- **Sender/deployer:** a separate test-only wallet that will deploy and send tokens.
- **Receiver:** a different wallet address you control, used only for this test
  user's deposit custody. Do not reuse another user's or a reserve/payout address.

Keep their keys in your own wallet. Only the receiver's **public `0x…` address**
is imported into this application. Receiving a token transfer does not require the
receiver to have gas; the sender needs test BNB.

Configure your wallet for BNB Smart Chain testnet:

| Setting | Value |
| --- | --- |
| Chain ID | `97` |
| Currency | `tBNB` |
| RPC | `https://bsc-testnet-rpc.publicnode.com` |
| Explorer | `https://testnet.bscscan.com` |

Get test BNB from the [BNB Chain faucet](https://www.bnbchain.org/en/testnet-faucet)
or one of the alternatives linked in the
[official faucet documentation](https://docs.bnbchain.org/bnb-smart-chain/developers/faucet/).
Faucet eligibility limits can vary. Do not send mainnet funds to this application.

## 2. Deploy the prepared token from your wallet

Skip this step if you already have a reviewed 18-decimal BEP-20 test token on chain 97.

1. Open **https://remix.ethereum.org**, checking the exact hostname.
2. Create `UniqueTradeTestToken.sol` and copy the source from
   `novikov/testnet/UniqueTradeTestToken.sol` into it.
3. Compile with Solidity **0.8.24**, EVM version **paris**. The OpenZeppelin
   dependency is pinned to version **5.4.0** in the import URL.
4. In Deploy & Run, choose your browser-wallet provider, not the Remix VM.
   Confirm that the connected account is the test sender and its network is
   **chain 97** before approving deployment. The constructor also rejects
   deployment on other chains.
5. Deploy with **zero native BNB value**. Only a test-BNB gas fee is needed.
6. Wait for success on the testnet explorer and copy the deployed contract address.

The contract creates **1,000,000 tUSDT**, with **18 decimals**, in the deploying
wallet on chain. It has no additional mint function. These are test assets:
they are not issued by Tether, have no backing or redemption promise, and must
never be sold or represented as real USDT. No application balance is created
by deploying the token.

Import the deployed token address into the sender wallet to display its balance.
The application currently labels its configured test asset “USDT”; for this
procedure that label refers only to this valueless test token.

## 3. Complete application configuration before sending anything

Provide the token contract and the receiver's public address to the operator.
Neither is a password. Do not provide wallet private keys.

Before enabling deposits, the operator must:

1. Verify both RPCs return chain 97 and agree on a sufficiently old block.
2. Verify the deployed contract has bytecode and returns 18 decimals on both RPCs,
   then configure `BSC_TEST_TOKEN_CONTRACT` with that exact contract address.
3. Confirm database connectivity and inspect existing settings and the custody
   ledger account. A missing `platform:custody` account needs a zero-balance
   configuration record with normal side `debit`; never insert fabricated funds
   or run an old seed to obtain it.
4. Import the receiver into the unused deposit pool with the existing command:

   ```sh
   php novikov/bin/import-deposit-address.php 0xRECEIVING_ADDRESS testnet-deposit-wallet
   ```

   Replace the placeholder with the verified receiver. Confirm an existing
   address has not already been assigned; do not reassign another user's address.
5. Set `deposit_scan_cursor` through audited administrator Settings to a current
   block **before the test transfer**, and `required_confirmations` to at least
   `15`. Enable `testnet_deposits_enabled` only after the checks pass. Leave
   withdrawals, investments and referral processing disabled; keep all
   real-money flags false.
6. Confirm the intended test user's account is active and complete the required
   account review and risk acknowledgement without misrepresenting real KYC.
7. Confirm the running application has loaded the new token configuration and
   the Telegram bot is processing messages.

These are setup requirements, not a claim that any configuration or database
write has already been performed. A deployment/readiness or database-connection
failure must be resolved before the test.

## 4. Make one small deposit

1. Send `/start` to the bot, then open **Cabinet → Top up balance**.
2. Check that the bot displays the expected receiver and **BSC testnet, chain 97**.
3. From the sender wallet, send **1 tUSDT** of the exact configured token to that
   assigned address. Use a normal ERC-20 transfer. Do not send BNB as the deposit,
   approve an unknown contract, or submit a mainnet transaction.
4. Keep the transaction hash. Confirm success on `https://testnet.bscscan.com`.
5. Run the existing monitor from the project root:

   ```sh
   php novikov/cron/verify_deposits.php
   ```

6. Allow at least the configured number of block confirmations, then run it
   again. Recent transfers may be pending or not yet visible to both providers.
   Each scan covers at most 500 blocks; a behind cursor may need additional runs.
7. Check administrator Deposits for status `credited` and the user's available
   balance for an increase of exactly **1 test token**.
8. Run verification once more: the same transaction/log must not increase the
   balance again. A notification can be delivered separately with
   `php novikov/cron/process_notifications.php` once its delivery is configured.

The Telegram webhook worker does **not** schedule the deposit monitor. Use the
manual runs above for the initial test; continuous scanning needs an explicitly
configured scheduler. Do not start withdrawal or investment jobs for this test.

If verification fails, stop and investigate. Do not directly edit balances,
delete journals, lower confirmations below 15, bypass either RPC, or replace
the database.
