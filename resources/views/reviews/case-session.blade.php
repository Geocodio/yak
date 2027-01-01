<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>Opening the case</title></head>
<body>
<script>
    try {
        localStorage.clear();
        sessionStorage.clear();
        Object.entries({{ Js::from((object) $storage) }}).forEach(function (entry) {
            localStorage.setItem(entry[0], entry[1]);
        });
    } catch (_) {}
    location.replace({{ Js::from($to) }});
</script>
</body>
</html>
