# Move for Paymenter

Bring your whole shop into Paymenter: from WHMCS, Blesta, FOSSBilling, another Paymenter, or tables. Look at it first, then move it with one press, and take it back with another. Part of Bloxent, by Zrzur.

<!-- cover -->
![Move for Paymenter: bring your whole shop along](art/cover.png)
<!-- /cover -->

## What moves

- **Customers** with their address, tax number, credit, and the day they came. From WHMCS, FOSSBilling and Paymenter most people sign in with their old password. Others get a new one with "Forgot password", and you get the list of them.
- **Products** with categories, prices for each time and currency, setup fees, stock, and the options people choose from.
- **Services** with their price, the day until which they are paid, their state, chosen options, and a cancellation somebody has asked for.
- **Bills** with their number, lines, tax, payments, fees and refunds. They end with the same total as before, to the cent.
- **Coupons, credit and tickets**, with every answer.
- **Domains and additions** become services too, so their bills go on.

## How it goes

- **From a dump or from the database.** A file from mysqldump or phpMyAdmin is enough. When this server may reach the old database, it is read directly, and only read.
- **First it only looks.** It tells you how much would move, what stays behind, and why, one by one. Nothing is written.
- **Your shop goes on as it is.** Nothing is emptied. A customer who is here already keeps the account, and the old things are added to it.
- **Nobody hears of it.** No letter goes out, no server is made and no money is taken.
- **Some calm days.** No moved service is paused in the first two weeks, or as many days as you like.
- **Bring what is new.** Let the old shop run on while you try the new one. On the last evening, only what is new or has changed comes along. What you changed here stays.
- **Take it back.** Everything the move made goes away again. What somebody has worked with since stays, and you see what that is.
- **Sums to compare**: paid and open bills for each currency, so you can hold them against the reports of your old shop.

## Take out

- **Everything as tables**, one CSV file for each kind of thing. For your own keeping, or for a move into another Paymenter.
- **Empty tables** for a shop nobody can read by itself. Fill in what you have, leave out what you have not.

## Good to know

- Paymenter has its own command for WHMCS. It empties the shop first. Move adds to what is there.
- These stay behind: saved cards and payment agreements, files in tickets, fields you made yourself, your team, and passwords of servers.
- Bills keep their numbers. When a number is here already, the old one gets `OLD-` in front.
- It goes on by itself in the background, also when you close the page.
- Access to the old database is kept encrypted, and forgotten when you press Finish.

<!-- pictures -->
## In pictures

### First it only looks

How much would move, what is here already, and what stays behind. Nothing is written yet.

![The trial of a move, with numbers for each kind of thing](art/trial.webp)

### Every bill, to the cent

Hold the sums against the reports of your old shop, and read why something stays behind.

![Sums of the bills, and the list of what stays behind](art/sums.webp)

### From the shop you have now

WHMCS, Blesta, FOSSBilling, another Paymenter, or tables you fill in yourself.

![The first step: where do you come from](art/new.webp)

### Moved, and still not final

Bring what is new since then, finish, or take it all back.

![A finished move with its buttons](art/moved.webp)

### Everything out again

All your things as tables, whenever you like.

![The page to take everything out](art/out.webp)

<!-- /pictures -->

## Put it in

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install move` on the command line. By hand:
<!-- /way -->

1. Put the folder `BloxentMove` into `extensions/Others` of your Paymenter.
2. Admin area, **Extensions**, install **Move**.
3. **Move** in the menu, **Bring in a shop**. Read the trial, then move.

A file up to 12 MB can be chosen in the page. Put bigger ones into `storage/app/bxmove` on the server, then choose them from the list. The scheduler of Paymenter has to run, as for Paymenter itself. A role needs the right to use Move, and only people you trust with everything should have it.

## Tried, and not tried

Tried in Paymenter 1.6.3 with 179 checks: dumps with every odd sign, broken and cut files, each kind of shop, bills of every shape down to the cent, customers who are here already, a second round, the way back, and who may see what. A shop with 412 customers and 3,180 bills moved in and went back again.

Not tried: a real old shop. The ones we moved are made up by us, after the tables of WHMCS, Blesta and FOSSBilling. Versions and additions differ, so read the trial closely and keep a copy of your database. If something does not fit, open an issue here, without names of customers.

## Tests

`tests/run.sh <container>` runs them in a local Paymenter in Docker. Never on a shop with customers.

Bloxent by Zrzur. See `LICENSE`.
