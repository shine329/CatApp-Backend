# Phone alerts (Firebase)

The backend sends customer alerts through Firebase Cloud Messaging, which is free. Two files come from one Firebase project: one goes into the app, the other (a secret) goes to Railway.

## 1. Create the project

1. Open <https://console.firebase.google.com>, sign in and create a project, e.g. `CatApp`. Google Analytics is not needed.
2. In the project overview, add an **Android** app. Package name: `com.catapp.catapp` (exactly). Nickname and SHA-1 can stay empty.
3. Download `google-services.json`. Skip the remaining setup screens; the code is already in the app.

## 2. The app

Put the file at `CatApp/android/app/google-services.json` (it is git-ignored) and run the app again on the phone. Without the file the app builds and works as before, only without alerts.

## 3. The backend

1. In Firebase: **Project settings → Service accounts → Generate new private key**. A second JSON file downloads. **This one is a secret**: never put it in the app, in Git or in a chat.
2. In Railway, open the CatApp-Backend service → **Variables**, add `FIREBASE_SERVICE_ACCOUNT` and paste the whole text of that file as the value. If Railway changes the line breaks, paste the base64 of the file instead; both work.
3. If you run a separate `scheduler` service, add the same variable there (it sends "your proposal expires tomorrow").
4. **Deploy**, then delete the downloaded file.

## 4. Try it

1. Sign in on the phone and accept the notification question (it appears once you have a submitted event; or **Profile → Notification preferences → Turn on alerts**).
2. Close the app, then send the customer a message from the console's **Communication** page. The phone shows "New message from CatApp"; tapping it opens the chat.

Nothing arrives? Search the Railway logs for `Phone alert failed` or `FIREBASE_SERVICE_ACCOUNT`. If the key ever leaks, delete it under **Google Cloud → IAM → Service accounts → Keys** and make a new one.

iPhone needs an Apple developer account and is not set up.
