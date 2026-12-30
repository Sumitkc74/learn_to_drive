import 'dart:convert';
import 'package:learn_to_drive/Services/session.dart';
import 'package:flutter/material.dart';
import 'package:get/get.dart';
import 'package:http/http.dart' as http;

import 'package:learn_to_drive/models/access_token_model.dart';
import 'package:learn_to_drive/models/current_user_model.dart';
import 'package:learn_to_drive/Services/Repo/auth_services_repo.dart';
import 'package:learn_to_drive/Screens/navigator.dart';
import 'package:learn_to_drive/Screens/AuthScreen/login.dart';
import 'package:learn_to_drive/Services/learner_api.dart';

/// Normalizes a demo-login payload (POST learner/demo-login/{role})
/// whose token may be a string or a map and whose user may be nested
/// under data. Returns null when no usable token/user is present.
({CurrentUser user, AccessToken token})? normalizeDemoSession(
  Map<String, dynamic> payload, {
  String? demoRole,
}) {
  final root = payload['data'] is Map
      ? Map<String, dynamic>.from(payload['data'])
      : payload;
  final rawUser = root['user'] ?? payload['user'];
  final rawToken = root['token'] ?? payload['token'] ?? root['access_token'];
  if (rawUser is! Map) return null;
  final user = Map<String, dynamic>.from(rawUser);
  final id = int.tryParse('${user['id'] ?? ''}');
  String? tokenValue;
  String? expiresAt;
  if (rawToken is String) {
    tokenValue = rawToken;
  } else if (rawToken is Map) {
    tokenValue = '${rawToken['access_token'] ?? rawToken['token'] ?? ''}';
    expiresAt = rawToken['expires_at']?.toString();
  }
  if (id == null || tokenValue == null || tokenValue.isEmpty) return null;
  return (
    user: CurrentUser(
      id: id,
      name: user['name']?.toString(),
      email: user['email']?.toString(),
      phoneNumber:
          (user['phoneNumber'] ?? user['phone_number'] ?? user['phone'])
              ?.toString(),
      role: user['role']?.toString(),
      // The requested demo role marks this as a demo session for
      // the role-switch bar; a backend-sent demo_role also counts.
      demoRole: CurrentUser.validDemoRole(
        demoRole ?? user['demo_role'] ?? user['demoRole'],
      ),
    ),
    token: AccessToken(
      accessToken: tokenValue,
      tokenType: 'Bearer',
      // Session.restore drops tokens without a future expiry.
      expiresAt:
          expiresAt ??
          DateTime.now().add(const Duration(days: 7)).toIso8601String(),
    ),
  );
}

class AuthController extends GetxController {
  // Do not display HTML error pages or raw exception details from the transport.
  Future<http.Response> _request(
    Future<http.Response> Function() action,
  ) async {
    try {
      final response = await action();
      final data = jsonDecode(response.body);
      if (data is! Map) throw const FormatException();
      if (response.statusCode >= 500) throw const FormatException();
      data['message'] ??= 'Please check your details and try again.';
      return http.Response(jsonEncode(data), response.statusCode);
    } catch (_) {
      return http.Response(
        jsonEncode({
          'status': false,
          'message':
              'Unable to complete the request. Check your connection and try again.',
        }),
        503,
      );
    }
  }

  bool _validateSession(dynamic data) {
    if (data is! Map ||
        data['user'] is! Map ||
        data['user']['id'] is! int ||
        data['token'] is! Map ||
        data['token']['access_token'] is! String ||
        (data['token']['access_token'] as String).isEmpty) {
      Get.snackbar(
        'Sign-in failed',
        'The server returned an invalid sign-in response.',
      );
      return false;
    }
    return true;
  }

  var loading = false.obs;

  Future<void> login({
    required String email,
    required String password,
    String? mfaCode,
  }) async {
    if (loading.value && mfaCode == null) return;
    loading.value = true;
    try {
      if (email.isNotEmpty && password.isNotEmpty) {
        http.Response response = await _request(
          () => AuthServicesRepo.login(email, password, mfaCode: mfaCode),
        );
        Map responseMap = jsonDecode(response.body);
        if (responseMap['mfa_required'] == true) {
          final codeController = TextEditingController();
          final code = await Get.dialog<String>(
            AlertDialog(
              title: Text('Two-step verification'.tr),
              content: TextField(
                controller: codeController,
                decoration: InputDecoration(
                  labelText: 'Authenticator or recovery code'.tr,
                ),
              ),
              actions: [
                TextButton(
                  onPressed: () => Get.back(),
                  child: Text('Cancel'.tr),
                ),
                TextButton(
                  onPressed: () => Get.back(result: codeController.text.trim()),
                  child: Text('Continue'.tr),
                ),
              ],
            ),
          );
          codeController.dispose();
          if (code != null && code.isNotEmpty) {
            await login(email: email, password: password, mfaCode: code);
          }
          return;
        }
        if (response.statusCode == 200 && responseMap['status'] != false) {
          if (!_validateSession(responseMap)) return;
          Session.clear();
          currentUser = CurrentUser.fromJson(responseMap['user']);
          accessToken = AccessToken.fromJson(responseMap['token']);
          await Session.persist();
          Get.offAll(() => const NavigationPage());
          Get.snackbar(
            "Success",
            responseMap["message"],
            backgroundColor: Colors.green,
          );
        } else {
          Get.snackbar("Failed", responseMap["message"]);
        }
      } else {
        Get.snackbar("Failed", "Enter all the required fields");
      }
    } finally {
      loading.value = false;
    }
  }

  /// Signs in to a demo account. Also used by the demo bar:
  /// Switch role passes the picked role, Reset passes the current
  /// role again for a fresh demo session. The legacy 'student'
  /// kind canonicalizes to 'premium', as on the backend.
  Future<void> demoLogin(String role) async {
    final canonical = CurrentUser.validDemoRole(role);
    if (loading.value || canonical == null) return;
    loading.value = true;
    try {
      final result = await LearnerApi.call(
        'learner/demo-login/$canonical',
        method: 'POST',
      );
      final session = normalizeDemoSession(result, demoRole: canonical);
      if (session == null) {
        Get.snackbar(
          'Sign-in failed'.tr,
          'The server returned an invalid sign-in response.'.tr,
        );
        return;
      }
      Session.clear();
      currentUser = session.user;
      accessToken = session.token;
      await Session.persist();
      Get.offAll(() => const NavigationPage());
      Get.snackbar(
        'Success'.tr,
        (result['message'] ?? 'Signed in to the demo.').toString().tr,
        backgroundColor: Colors.green,
      );
    } catch (error) {
      Get.snackbar(
        'Failed'.tr,
        error is LearnerApiError ? error.message.tr : 'Please try again.'.tr,
      );
    } finally {
      loading.value = false;
    }
  }

  Future<void> register({
    required String firstName,
    required String lastName,
    required String email,
    required String phoneNumber,
    required String password,
    required String confirmPassword,
    required bool termsAccepted,
    required bool ageConfirmed,
  }) async {
    if (loading.value) return;
    loading.value = true;
    try {
      if (!termsAccepted || !ageConfirmed) {
        Get.snackbar(
          "Failed",
          'Please accept the terms and confirm you are 18 or older',
        );
        return;
      }
      bool emailValid = RegExp(
        r"^[a-zA-Z0-9.a-zA-Z0-9.!#$%&'*+-/=?^_`{|}~]+@[a-zA-Z0-9]+\.[a-zA-Z]+",
      ).hasMatch(email);
      if (emailValid) {
        if (password == confirmPassword) {
          String name = "$firstName $lastName";
          final http.Response response = await _request(
            () => AuthServicesRepo.register(name, email, phoneNumber, password),
          );
          Map responseMap = jsonDecode(response.body);
          if (response.statusCode == 200 && responseMap['status'] != false) {
            if (!_validateSession(responseMap['data'])) return;
            Session.clear();
            currentUser = CurrentUser.fromJson(responseMap['data']['user']);
            accessToken = AccessToken.fromJson(responseMap['data']['token']);
            await Session.persist();
            Get.offAll(() => const NavigationPage());
            Get.snackbar(
              "Registration Successful",
              responseMap["message"],
              backgroundColor: Colors.green,
            );
          } else {
            Get.snackbar("Failed", responseMap["message"]);
          }
        } else {
          Get.snackbar("Failed", 'Enter same password to confirm');
        }
      } else {
        Get.snackbar("Invalid Email", 'Enter a valid email address');
      }
    } finally {
      loading.value = false;
    }
  }

  Future<void> logout() async {
    final response = await _request(() => AuthServicesRepo.logout());
    Session.clear();
    Get.offAll(() => const LoginScreen());
    Get.snackbar(
      'Signed out',
      response.statusCode == 200
          ? 'You have been signed out.'
          : 'Signed out on this device. Server sign-out could not be confirmed.',
    );
  }

  Future<void> changePassword({
    required String currentPassword,
    required String newPassword,
    required String confirmNewPassword,
  }) async {
    if (currentPassword.isNotEmpty &&
        newPassword.isNotEmpty &&
        confirmNewPassword.isNotEmpty) {
      if (newPassword == confirmNewPassword) {
        if (newPassword != currentPassword) {
          http.Response response = await _request(
            () => AuthServicesRepo.changePassword(currentPassword, newPassword),
          );
          Map responseMap = jsonDecode(response.body);
          if (response.statusCode == 200 && responseMap['status'] != false) {
            Get.back();
            Get.snackbar(
              "Success",
              responseMap["message"],
              backgroundColor: Colors.green,
            );
          } else {
            Get.snackbar("Failed", responseMap["message"]);
          }
        } else {
          Get.snackbar(
            "Failed",
            'Current password and new password cannot be same',
          );
        }
      } else {
        Get.snackbar(
          "Failed",
          'Please enter same password in confirm password',
        );
      }
    } else {
      Get.snackbar("Failed", 'Enter all the required fields');
    }
  }

  Future<void> forgotPassword({required String email}) async {
    if (email.isNotEmpty) {
      http.Response response = await _request(
        () => AuthServicesRepo.resetPassword(email),
      );
      Map responseMap = jsonDecode(response.body);
      if (response.statusCode == 200 && responseMap['status'] != false) {
        Get.offAll(() => const LoginScreen());
        Get.snackbar(
          'Check your email',
          'If your account is eligible, follow the reset instructions sent to your email.',
        );
      } else {
        Get.snackbar('Failed', responseMap["message"]);
      }
    } else {
      Get.snackbar('Failed', 'Enter your email address');
    }
  }
}
