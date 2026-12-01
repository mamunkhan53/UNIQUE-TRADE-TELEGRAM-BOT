// SPDX-License-Identifier: MIT
pragma solidity ^0.8.24;

import "https://raw.githubusercontent.com/OpenZeppelin/openzeppelin-contracts/v5.4.0/contracts/token/ERC20/ERC20.sol";

/// @notice Valueless deposit-test asset, not Tether USD or a redeemable stablecoin.
/// @dev Fixed supply, 18 decimals, no owner, fees, additional minting or upgrade hooks.
contract UniqueTradeTestToken is ERC20 {
    constructor() ERC20("Unique Trade Test USDT", "tUSDT") {
        require(block.chainid == 97, "BSC testnet chain 97 only");
        _mint(msg.sender, 1_000_000 * 10 ** decimals());
    }
}
