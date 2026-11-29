---
name: MySQL DDL check constraints
description: MySQL restrictions for checks that overlap with generated IDs or foreign-key nulling.
---
MySQL rejects `CHECK` constraints that reference an `AUTO_INCREMENT` column, and it rejects checks on a column used by an `ON DELETE SET NULL` foreign key action. For self-reference validation, use a trigger or application validation. For relationships whose nulling would violate another column invariant, prefer `RESTRICT` or enforce the coordinated change in a trigger.

**Why:** Isolated MySQL 8 schema validation exposed both restrictions before any application database was modified.

**How to apply:** Validate new DDL against an isolated MySQL instance before provisioning. Do not weaken delete behavior merely to make a check constraint compile.
