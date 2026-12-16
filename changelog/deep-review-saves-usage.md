---
title: Deep reviews use less of the shared Claude account
kind: feature
icon: gauge
---
- A deep review now waits for the 5-hour limit to reset when the account is above 80%, and the review page says what it is waiting for.
- A deep review starts for large changes by counting only code, so tests, docs and generated files no longer make a change look large.
- The logic check runs twice instead of three times, and three times only on changes that touch an area that always needs a person.
