import 'dart:convert';
import 'package:dio/dio.dart';
import '../core/network/api_client.dart';
import '../core/network/api_endpoints.dart';
import '../core/utils/app_preferences.dart';
import '../models/user_model.dart';

class AuthException implements Exception {
  final String message;
  final String? code;
  const AuthException(this.message, {this.code});

  @override
  String toString() => message;
}

class AuthService {
  final ApiClient _client = ApiClient();
  static const String userPrefKey = 'direct_job_cached_user';

  String _extractErrorMessage(DioException e, String fallback) {
    final data = e.response?.data;
    if (data is Map) {
      if (data['errors'] is Map) {
        final errors = data['errors'] as Map;
        if (errors.isNotEmpty) {
          final firstVal = errors.values.first;
          if (firstVal is List && firstVal.isNotEmpty) {
            return firstVal.first.toString();
          }
        }
      }
      final msg = data['message']?.toString() ?? data['error']?.toString();
      if (msg != null && msg.isNotEmpty) {
        return msg;
      }
    }
    if (e.type == DioExceptionType.connectionTimeout ||
        e.type == DioExceptionType.receiveTimeout ||
        e.type == DioExceptionType.connectionError) {
      return 'تعذر الاتصال بالخادم. يرجى التحقق من اتصال الإنترنت والمحاولة مجدداً.';
    }
    return fallback;
  }

  // --------------------------------------------------------------------------
  // USER CACHE & ACTIVE SESSION (no plaintext passwords ever stored locally)
  // --------------------------------------------------------------------------
  Future<UserModel?> getCachedUser() async {
    try {
      final token = await _client.getToken();
      if (token == null || token.isEmpty) {
        return null;
      }
      final userJson = await AppPreferences.getString(userPrefKey);
      if (userJson != null && userJson.isNotEmpty) {
        final decoded = jsonDecode(userJson);
        if (decoded is Map<String, dynamic>) {
          return UserModel.fromJson(decoded);
        } else if (decoded is Map) {
          return UserModel.fromJson(Map<String, dynamic>.from(decoded));
        }
      }
    } catch (_) {}
    return null;
  }

  Future<void> cacheUser(UserModel user) async {
    await _cacheUser(user);
  }

  Future<void> _cacheUser(UserModel user) async {
    try {
      await AppPreferences.setString(userPrefKey, jsonEncode(user.toJson()));
      await AppPreferences.setBool('onboarding_completed', true);
      await AppPreferences.setBool('is_logged_in', true);
      await AppPreferences.setString('cached_user_role', user.role.toApiString());
    } catch (_) {}
  }

  // --------------------------------------------------------------------------
  // LOGIN (Live Server Authentication)
  // --------------------------------------------------------------------------
  Future<UserModel> login({required String loginId, required String password}) async {
    final cleanInput = loginId.trim();
    if (cleanInput.isEmpty || password.isEmpty) {
      throw const AuthException(
        'يرجى إدخال البريد الإلكتروني أو رقم الهاتف وكلمة المرور.',
        code: 'missing_credentials',
      );
    }

    try {
      final response = await _client.dio.post(
        ApiEndpoints.login,
        data: {'login': cleanInput, 'password': password},
      );
      final body = response.data;
      if (body is Map && body['data'] != null) {
        final rawData = body['data'];
        final userData = rawData is Map ? (rawData['user'] ?? rawData) : null;
        if (userData is Map) {
          final user = UserModel.fromJson(Map<String, dynamic>.from(userData));
          final token = body['token'] ?? (rawData is Map ? rawData['token'] : null);
          if (token == null || token.toString().isEmpty) {
            throw const AuthException(
              'فشل إنشاء جلسة تسجيل الدخول. يرجى المحاولة مجدداً.',
              code: 'missing_token',
            );
          }
          await _client.saveToken(token.toString());
          await _cacheUser(user);
          return user;
        }
      }
      throw const AuthException(
        'استجابة غير متوقعة من الخادم. يرجى المحاولة مجدداً.',
        code: 'invalid_response',
      );
    } on DioException catch (e) {
      throw AuthException(
        _extractErrorMessage(
          e,
          'بيانات الدخول غير صحيحة. يرجى التحقق من البريد أو رقم الهاتف وكلمة المرور.',
        ),
        code: 'invalid_credentials',
      );
    }
  }

  // --------------------------------------------------------------------------
  // APPLICANT REGISTRATION (Live Server)
  // --------------------------------------------------------------------------
  Future<UserModel> registerApplicant({
    required String fullName,
    required String email,
    required String phone,
    required String password,
    String? governorate,
    String? profession,
    String? nationality,
    String? countryOfResidence,
    int? experienceYears,
    String? bio,
  }) async {
    final payload = {
      'full_name': fullName.trim(),
      'email': email.trim(),
      'phone': phone.trim(),
      'password': password,
      'role': 'applicant',
      'governorate': governorate ?? 'محافظة العاصمة',
      'profession': profession ?? 'عام',
      'nationality': nationality ?? 'Kuwait',
      'country_of_residence': countryOfResidence ?? 'Kuwait',
      'experience_years': experienceYears,
      'bio': bio,
    };

    try {
      final response = await _client.dio.post(ApiEndpoints.register, data: payload);
      final body = response.data;
      if (body is Map && body['data'] is Map) {
        final token = body['token'];
        if (token != null && token.toString().isNotEmpty) {
          await _client.saveToken(token.toString());
        }
        final user = UserModel.fromJson(Map<String, dynamic>.from(body['data'] as Map));
        await _cacheUser(user);
        return user;
      }
      throw const AuthException(
        'فشل إنشاء الحساب. يرجى المحاولة مجدداً.',
        code: 'invalid_response',
      );
    } on DioException catch (e) {
      throw AuthException(
        _extractErrorMessage(
          e,
          'فشل إنشاء الحساب. قد يكون البريد الإلكتروني أو رقم الهاتف مسجلاً مسبقاً.',
        ),
        code: 'registration_rejected',
      );
    }
  }

  // --------------------------------------------------------------------------
  // COMPANY REGISTRATION (Live Server)
  // --------------------------------------------------------------------------
  Future<UserModel> registerCompany({
    required String companyName,
    required String contactPerson,
    required String email,
    required String phone,
    required String password,
    required String commercialLicense,
    required String governorate,
  }) async {
    final payload = {
      'company_name': companyName.trim(),
      'full_name': contactPerson.trim(),
      'email': email.trim(),
      'phone': phone.trim(),
      'password': password,
      'commercial_license': commercialLicense.trim(),
      'governorate': governorate,
      'role': 'company',
    };

    try {
      final response = await _client.dio.post(ApiEndpoints.registerCompany, data: payload);
      final body = response.data;
      if (body is Map && body['data'] is Map) {
        final token = body['token'];
        if (token != null && token.toString().isNotEmpty) {
          await _client.saveToken(token.toString());
        }
        final user = UserModel.fromJson(Map<String, dynamic>.from(body['data'] as Map));
        await _cacheUser(user);
        return user;
      }
      throw const AuthException(
        'فشل تسجيل الشركة. يرجى المحاولة مجدداً.',
        code: 'invalid_response',
      );
    } on DioException catch (e) {
      throw AuthException(
        _extractErrorMessage(
          e,
          'فشل تسجيل الشركة. قد يكون البريد الإلكتروني أو رقم الهاتف مسجلاً مسبقاً.',
        ),
        code: 'registration_rejected',
      );
    }
  }

  // --------------------------------------------------------------------------
  // OTP, FORGOT PASSWORD & CHANGE PASSWORD
  // --------------------------------------------------------------------------
  Future<bool> verifyOtp(String code) async {
    try {
      final response = await _client.dio.post(ApiEndpoints.verifyOtp, data: {'code': code.trim()});
      return response.statusCode == 200;
    } catch (_) {
      return false;
    }
  }

  Future<String> forgotPassword({required String loginId}) async {
    final cleanInput = loginId.trim();
    if (cleanInput.isEmpty) {
      throw const AuthException('يرجى إدخال البريد الإلكتروني أو رقم الهاتف.');
    }
    try {
      final response = await _client.dio.post(
        ApiEndpoints.forgotPassword,
        data: {'login': cleanInput},
      );
      final body = response.data;
      if (body is Map && body['data'] is Map && body['data']['message'] != null) {
        return body['data']['message'].toString();
      }
      return 'إذا كان الحساب مسجلاً لدينا، سيتم إرسال تعليمات إعادة تعيين كلمة المرور.';
    } on DioException catch (e) {
      throw AuthException(
        _extractErrorMessage(e, 'تعذر إرسال طلب استعادة كلمة المرور. يرجى المحاولة لاحقاً.'),
      );
    }
  }

  Future<void> changePassword({
    required String currentPassword,
    required String newPassword,
  }) async {
    try {
      await _client.dio.post(
        ApiEndpoints.changePassword,
        data: {
          'current_password': currentPassword,
          'new_password': newPassword,
        },
      );
    } on DioException catch (e) {
      throw AuthException(
        _extractErrorMessage(e, 'فشل تغيير كلمة المرور. يرجى التحقق من كلمة المرور الحالية.'),
      );
    }
  }

  // --------------------------------------------------------------------------
  // LOGOUT & PERMANENT ACCOUNT DELETION
  // --------------------------------------------------------------------------
  Future<void> logout() async {
    try {
      await _client.dio
          .post(ApiEndpoints.logout)
          .timeout(const Duration(seconds: 5));
    } catch (_) {}
    await _client.clearToken();
    try {
      await AppPreferences.remove(userPrefKey);
      await AppPreferences.setBool('is_logged_in', false);
      await AppPreferences.remove('cached_user_role');
    } catch (_) {}
  }

  Future<void> deleteAccount({required String password}) async {
    try {
      final response = await _client.dio.delete(
        ApiEndpoints.deleteAccount,
        data: {'password': password},
      );
      if (response.statusCode != null && response.statusCode! >= 400) {
        throw const AuthException('فشل حذف الحساب من الخادم. يرجى المحاولة لاحقاً.');
      }
    } on DioException catch (e) {
      throw AuthException(
        _extractErrorMessage(e, 'تعذر حذف الحساب. يرجى التحقق من كلمة المرور والاتصال بالإنترنت.'),
      );
    }
    await _client.clearToken();
    try {
      await AppPreferences.remove(userPrefKey);
      await AppPreferences.setBool('is_logged_in', false);
      await AppPreferences.remove('cached_user_role');
    } catch (_) {}
  }
}
